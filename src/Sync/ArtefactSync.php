<?php
/**
 * Pulls the apex artefacts from Globetrotters and updates the cache + state.
 *
 * @package Globetrotters\AiPresence
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Sync;

use Globetrotters\AiPresence\Cache\ArtefactCache;
use Globetrotters\AiPresence\Client\Fetcher;
use Globetrotters\AiPresence\Serving\ContentTypes;
use Globetrotters\AiPresence\Serving\IndexNowKey;
use Globetrotters\AiPresence\Serving\ServedSet;
use Globetrotters\AiPresence\Settings\Options;
use stdClass;

/**
 * Orchestrates one refresh: fetch the full file set, resolve the version
 * marker, hash the content, store the bundle, and re-derive where the
 * Globetrotters-hosted copy is published (see {@see PresenceOrigin}).
 *
 * A run only overwrites the cached bundle when *every* required file is
 * fetched successfully and every JSON artefact is a well-formed document. On
 * any required-file failure — and equally on a rejected JSON artefact, an
 * all-empty pull or a cache write that does not land — it aborts and records
 * the error, leaving the previous (stale) bundle in place to keep serving.
 */
final class ArtefactSync {

	private Fetcher $client;
	private ArtefactCache $cache;
	private Options $options;
	private ?RefreshLock $lock;

	/**
	 * Build the sync.
	 *
	 * @param Fetcher          $client  Fetches from the website URL.
	 * @param ArtefactCache    $cache   Where the bundle is stored.
	 * @param Options          $options Plugin options.
	 * @param RefreshLock|null $lock    One refresh at a time; none when null.
	 */
	public function __construct( Fetcher $client, ArtefactCache $cache, Options $options, ?RefreshLock $lock = null ) {
		$this->client  = $client;
		$this->cache   = $cache;
		$this->options = $options;
		$this->lock    = $lock;
	}

	/**
	 * Run a sync. Safe to call from cron, activation, or a manual refresh.
	 *
	 * A run that finds another one in progress stands down at once, fetching
	 * and recording nothing: the one holding the lock is already pulling the
	 * same set, and its outcome is the one the state should show.
	 */
	public function run(): SyncResult {
		if ( null !== $this->lock && ! $this->lock->acquire() ) {
			return new SyncResult(
				false,
				false,
				$this->cache->version(),
				array( __( 'A refresh is already running; this one was skipped.', 'globetrotters-ai-presence' ) ),
				true
			);
		}
		try {
			return $this->pull();
		} finally {
			if ( null !== $this->lock ) {
				$this->lock->release();
			}
		}
	}

	/**
	 * Pull, validate and store the full set, under the lock.
	 */
	private function pull(): SyncResult {
		$base_url = $this->options->base_url();
		if ( '' === $base_url ) {
			return $this->fail( array( __( 'No destination is connected yet.', 'globetrotters-ai-presence' ) ) );
		}
		// The artefacts are published at the customer's apex, homepage JSON-LD
		// included, so a cleartext pull lets anyone on the path rewrite the
		// site's presence. Refused before any fetch, and checked here rather
		// than only in the settings sanitizer: ``wp option update`` writes the
		// option without ever reaching it. Recorded as a failure, so the last
		// good bundle keeps serving and the admin notice says why.
		if ( ! Options::is_https_url( $base_url ) ) {
			return $this->fail( array( self::insecure_url_message() ) );
		}

		// The marker first: its ``served`` member says which files to pull. A
		// marker without one (or with one this plugin cannot read) leaves the
		// compiled tables in charge, exactly as before the member existed.
		$upstream         = $this->fetch_version_marker( $base_url );
		$listed_by_marker = null !== $upstream && null !== $upstream['served'];
		$listed           = $listed_by_marker ? $upstream['served'] : ServedSet::compiled();
		$previous         = ServedSet::from_stored( (string) $this->options->state()['served'] ) ?? ServedSet::compiled();

		$files  = array();
		$errors = array();

		foreach ( $listed->files() as $path => $type ) {
			$result = $this->client->fetch( $base_url . '/' . $path );
			if ( ! $result->is_ok() ) {
				$errors[] = $this->describe_failure( $path, $result->is_transport_error() ? $result->error_message() : (string) $result->status() );
				continue;
			}
			if ( strlen( $result->body() ) > Fetcher::MAX_BODY_BYTES ) {
				$errors[] = $this->describe_failure(
					$path,
					sprintf(
						/* translators: %d: maximum accepted body size in bytes. */
						__( 'response exceeds the %d-byte limit', 'globetrotters-ai-presence' ),
						Fetcher::MAX_BODY_BYTES
					)
				);
				continue;
			}
			$problem = self::unpublishable_json( $type, $result->body() );
			if ( null !== $problem ) {
				$errors[] = sprintf(
					/* translators: 1: file path, 2: why the document was refused. */
					__( 'Rejected /%1$s (%2$s).', 'globetrotters-ai-presence' ),
					$path,
					$problem
				);
				continue;
			}
			$files[ $path ] = $result->body();
		}

		// All-or-nothing: any single failure — a fetch or a rejected document —
		// aborts before anything is stored or stamped, and leaves the stale
		// bundle, its change date and its IndexNow key exactly as they were.
		if ( array() !== $errors ) {
			return $this->fail( $errors );
		}

		// An individual artefact may legitimately be empty, but a well-behaved
		// origin never serves *every* required file empty at once. That signature
		// is a broken origin or an interposed proxy answering 200 with no body, so
		// refuse the pull rather than replace the last good bundle with blanks.
		// Tested without concatenating the bodies: each is capped at 1 MB, so an
		// implode() here would transiently allocate a second copy of the whole
		// bundle on a host that may only have tens of MB to spend.
		$non_empty = array_filter( $files, static fn( string $body ): bool => '' !== $body );
		if ( array() !== $files && array() === $non_empty ) {
			return $this->fail( array( __( 'Every artefact came back empty; keeping the last good bundle.', 'globetrotters-ai-presence' ) ) );
		}

		// Hashed over the listed files only, as the backend hashes its publish:
		// a file kept below is not part of it.
		$content_hash = $this->content_hash( $files );
		$kept         = $this->keep_until_gone( $base_url, $listed, $previous );
		$served       = $listed->with_kept( $kept['types'], $previous );
		// The marker is read again now the files are in. If the publish moved
		// meanwhile, the bodies may belong to either one and the set followed
		// is the older one: storing that would pair a marker with files and
		// routes it does not describe. Treated as a failed pull, so the last
		// good bundle keeps serving and the next hourly poll pulls again.
		$latest = $this->fetch_version_marker( $base_url );
		if ( null !== $latest && ( null === $upstream || $latest['body'] !== $upstream['body'] ) ) {
			return $this->fail( array( __( 'The presence was republished during this refresh; keeping the last good bundle until the next one.', 'globetrotters-ai-presence' ) ) );
		}
		$marker = $upstream ?? $this->synthesize_version_marker( $content_hash );

		// A pull is several blocking fetches. If the destination was cleared or
		// changed meanwhile — a save in another request, which has already
		// forgotten the old source — storing this would put back exactly what
		// that save removed, and a disconnected install schedules no refresh to
		// ever replace it. Nothing is recorded either: the state belongs to the
		// new source now.
		if ( ! $this->options->still_connected_to( $base_url ) ) {
			return new SyncResult(
				false,
				false,
				$this->cache->version(),
				array( __( 'The destination changed while this refresh was running; its result was discarded.', 'globetrotters-ai-presence' ) )
			);
		}

		// A pull that outlived the lock's lifetime lost it to a successor, which
		// is pulling the same set now: publishing this late result could put an
		// older bundle over the successor's. Discarded without a record, like a
		// run that found the lock taken.
		if ( null !== $this->lock && ! $this->lock->still_held() ) {
			return new SyncResult(
				false,
				false,
				$this->cache->version(),
				array( __( 'This refresh ran past its lock and another one took over; its result was discarded.', 'globetrotters-ai-presence' ) ),
				true
			);
		}

		$files                                += $kept['bodies'];
		$files[ ContentTypes::VERSION_MARKER ] = $marker['body'];

		// Change detection keys off the stable content hash, not the version
		// string: when Globetrotters serves no marker the version is synthesized
		// from a timestamp (see synthesize_version_marker) and would differ on every
		// run, reporting a spurious "changed" even for byte-identical content.
		// Kept files are outside ``content_hash`` (which matches the backend's
		// publish hash), so their bodies are tracked by a hash of their own: a
		// kept file refreshed or dropped on a 404 is a content change too.
		$previous_hash      = (string) $this->options->state()['content_hash'];
		$previous_kept_hash = (string) $this->options->state()['kept_hash'];
		$kept_hash          = array() === $kept['bodies'] ? '' : $this->content_hash( $kept['bodies'] );

		// A write that did not land must not advance the state: reporting success
		// for a bundle the cache does not hold would make installed_version and
		// content_hash describe artefacts this site cannot serve, and the admin
		// status page would report a healthy install that is silently stale.
		if ( ! $this->cache->store( $files, $marker['version'] ) ) {
			return $this->fail( array( __( 'Failed to persist the refreshed artefacts; keeping the last good bundle.', 'globetrotters-ai-presence' ) ) );
		}

		// Re-read on every successful pull, so a managed-hostname activation or
		// detach propagates on the normal refresh cycle with no customer action.
		// Read regardless of profile: switching to ``subdomain_breadcrumb`` in
		// Settings then takes effect immediately instead of waiting for a refresh.
		// The marker's own ``presenceOrigin`` when it states one, else derived
		// from ``ai.json`` as before the field existed.
		$presence_origin = '' !== $marker['presence_origin']
			? $marker['presence_origin']
			: PresenceOrigin::resolve( $files['ai.json'] ?? '' );

		$state = array(
			'installed_version' => $marker['version'],
			'presence_origin'   => $presence_origin,
			// Written on every successful pull, including when the marker
			// carries no key: a key that has been rotated away upstream must
			// stop being served here rather than linger from an earlier sync.
			// A *failed* pull writes nothing, so the last known key keeps
			// serving alongside the last known good bundle.
			'indexnow_key'      => $marker['indexnow_key'],
			// After a successful pull the installed bundle *is* the latest we
			// know of, so keep them in lockstep. This also makes the drift
			// notice work from cron (which never runs check_latest()): it only
			// diverges when a later check finds a newer upstream marker.
			'latest_version'    => $marker['version'],
			'content_hash'      => $content_hash,
			'kept_hash'         => $kept_hash,
			'last_refresh'      => time(),
			'last_error'        => '',
			// '' while the compiled tables are what was pulled and nothing was
			// kept beyond them: the stored state then reads as before.
			'served'            => $listed_by_marker || array() !== $kept['types'] ? $served->to_json() : '',
		);

		// Only stamped when the content actually moved. update_state() merges,
		// so an unchanged republish leaves the previous stamp standing rather
		// than advancing it — which is what keeps the generated sitemap's
		// <lastmod> a statement about the content and not about the cron.
		$changed = $previous_hash !== $content_hash || $previous_kept_hash !== $kept_hash;
		if ( $changed ) {
			$state['content_changed_at'] = time();
		}

		$this->options->update_state( $state );
		ServedSet::activate( $served );

		return new SyncResult( true, $changed, $marker['version'], array() );
	}

	/**
	 * Forget the current source: drop its bundle and everything learned from it.
	 *
	 * Stale-serve keeps the last good bundle when the *same* source fails. A
	 * bundle from a source the site no longer points at is not a fallback —
	 * serving it publishes a presence the customer withdrew, or another
	 * destination's — so a disconnect or a new destination clears it at once.
	 * The apex falls through to WordPress until a pull from the new source
	 * lands, which the settings save has already queued.
	 */
	public function forget(): void {
		$this->cache->clear();
		$this->options->reset_state();
		ServedSet::activate( null );
	}

	/**
	 * ``update_option_gtaip_settings`` callback: forget the source when the
	 * website URL was cleared or changed.
	 *
	 * Compared normalized, so a trailing slash, or a re-save that only changes
	 * other settings, is not a new source.
	 *
	 * @param mixed $old_value Settings before the update.
	 * @param mixed $value     Settings after it.
	 */
	public function forget_previous_source( $old_value, $value ): void {
		if ( self::website_url_of( $old_value ) !== self::website_url_of( $value ) ) {
			$this->forget();
		}
	}

	/**
	 * The normalized website URL in a raw settings value, or ''.
	 *
	 * @param mixed $settings Raw ``gtaip_settings`` value.
	 */
	private static function website_url_of( $settings ): string {
		return is_array( $settings ) && isset( $settings['website_url'] ) && is_string( $settings['website_url'] )
			? Options::normalize_url( $settings['website_url'] )
			: '';
	}

	/**
	 * Look up the latest version Globetrotters advertises, without pulling.
	 *
	 * Reads the upstream drift marker when one is served; returns an empty
	 * string when it isn't (in which case drift can't be detected ahead of a
	 * pull, but every refresh still self-heals it).
	 */
	public function check_latest(): string {
		$base_url = $this->options->base_url();
		if ( ! Options::is_https_url( $base_url ) ) {
			return '';
		}
		$result = $this->client->fetch( $base_url . '/' . ContentTypes::VERSION_MARKER );
		// An oversize body is truncated by the transport (see GtClient); treat it
		// like a missing marker rather than parsing a corrupt fragment.
		if ( ! $result->is_ok() || strlen( $result->body() ) > Fetcher::MAX_BODY_BYTES ) {
			return '';
		}
		$decoded = json_decode( $result->body(), true );
		return is_array( $decoded ) && isset( $decoded['version'] ) ? (string) $decoded['version'] : '';
	}

	/**
	 * Files served under ``$previous`` that ``$listed`` no longer names: each
	 * keeps serving until the origin answers 404 for it.
	 *
	 * A publish can leave a file out without the origin losing it (a failed
	 * catalog build skips the ``.well-known`` triad for that publish), so the
	 * origin marker contract never reads absence from ``files`` as a removal.
	 * Each such file still cached is fetched again: a ``404`` drops it, a good
	 * body replaces it, and anything else (a transport error, a ``5xx``, a
	 * body that is too large or not the JSON it should be) keeps the cached
	 * copy. None of it fails the pull, which only the listed files can do.
	 *
	 * @param string    $base_url Source base URL.
	 * @param ServedSet $listed   The set this pull fetched.
	 * @param ServedSet $previous The set the cache was served under.
	 * @return array{bodies: array<string, string>, types: array<string, string>}
	 */
	private function keep_until_gone( string $base_url, ServedSet $listed, ServedSet $previous ): array {
		$kept = array(
			'bodies' => array(),
			'types'  => array(),
		);
		foreach ( array_diff_key( $previous->files(), $listed->files() ) as $path => $type ) {
			$cached = $this->cache->get( (string) $path );
			if ( null === $cached ) {
				continue;
			}
			$result = $this->client->fetch( $base_url . '/' . $path );
			if ( ! $result->is_transport_error() && 404 === $result->status() ) {
				continue;
			}
			$fresh = $result->is_ok()
				&& strlen( $result->body() ) <= Fetcher::MAX_BODY_BYTES
				&& null === self::unpublishable_json( $type, $result->body() );

			$kept['bodies'][ $path ] = $fresh ? $result->body() : $cached;
			$kept['types'][ $path ]  = $type;
		}
		return $kept;
	}

	/**
	 * The version marker Globetrotters serves, or null when it serves none
	 * usable (the pull then synthesizes one).
	 *
	 * ``indexnow_key`` is this environment's IndexNow key when the marker
	 * carries one. It rides on the marker rather than being a fetched artefact
	 * of its own: a required path that 404s in every keyless environment would
	 * fail the whole sync there (see ``run()``), and a bundle *file* would have
	 * to be excluded from ``content_hash`` in three byte-matched
	 * implementations. The marker is already both synced and outside the hash.
	 * ``presence_origin`` and ``served`` are its two optional members of the
	 * origin marker contract, '' and null when absent or unusable.
	 *
	 * @param string $base_url Source base URL.
	 * @return array{body: string, version: string, indexnow_key: string, presence_origin: string, served: ?ServedSet}|null
	 */
	private function fetch_version_marker( string $base_url ): ?array {
		$result = $this->client->fetch( $base_url . '/' . ContentTypes::VERSION_MARKER );
		// Ignore an oversize (transport-truncated) marker and synthesize instead,
		// mirroring the required-files size guard in pull().
		if ( ! $result->is_ok() || strlen( $result->body() ) > Fetcher::MAX_BODY_BYTES ) {
			return null;
		}
		$decoded = json_decode( $result->body(), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['version'] ) ) {
			return null;
		}
		return array(
			'body'            => $result->body(),
			'version'         => (string) $decoded['version'],
			// Untrusted like every other byte from this origin, and the value
			// decides which path the router answers: anything outside
			// IndexNow's own key grammar reads as no key at all.
			'indexnow_key'    => IndexNowKey::sanitize( $decoded['indexnowKey'] ?? '' ),
			'presence_origin' => PresenceOrigin::from_marker( $decoded['presenceOrigin'] ?? null ),
			'served'          => ServedSet::from_marker( $result->body() ),
		);
	}

	/**
	 * A marker for an origin that serves none, from the freshly hashed content.
	 *
	 * @param string $content_hash Hash over the listed files.
	 * @return array{body: string, version: string, indexnow_key: string, presence_origin: string, served: null}
	 */
	private function synthesize_version_marker( string $content_hash ): array {
		$version = gmdate( 'Y-m-d-His' );
		$body    = (string) wp_json_encode(
			array(
				'generator'       => 'globetrotters-apex-wp-plugin',
				'destinationSlug' => $this->options->slug(),
				'version'         => $version,
				'contentHash'     => $content_hash,
				'builtAt'         => gmdate( 'c' ),
				'source'          => 'synthesized',
			)
		);

		return array(
			'body'            => $body,
			'version'         => $version,
			// A synthesized marker is what an origin serving no marker produces,
			// so there is nothing to learn a key, an origin or a set from.
			'indexnow_key'    => '',
			'presence_origin' => '',
			'served'          => null,
		);
	}

	/**
	 * Why a fetched JSON artefact cannot be published, or null when it can.
	 *
	 * Status and size only prove that *something* answered. A maintenance page,
	 * a login wall or a proxy error served with a 200 passes both, and publishing
	 * it would replace a working discovery document with HTML. So every JSON
	 * artefact has to parse, and to parse as the kind of document it is: an
	 * object, or for JSON-LD also a non-empty list of node objects.
	 *
	 * Deliberately no deeper than that. The document schemas are Globetrotters'
	 * to evolve, and a field-level check here would start rejecting legitimate
	 * publications the day a field moved. Text artefacts (``llms.txt``) are
	 * Markdown with no grammar to hold them to, and pass through untouched.
	 * Mirrors the Symfony bundle's ``ArtefactSync::unpublishableJson``.
	 *
	 * @param string $type Content-Type the file is served with.
	 * @param string $body Fetched body.
	 */
	private static function unpublishable_json( string $type, string $body ): ?string {
		// Compared on the media type alone, case-insensitively: the served set
		// can name any ``application/*+json`` type, in any case, and each one
		// must parse like ``application/json`` does.
		$essence    = strtolower( trim( explode( ';', $type, 2 )[0] ) );
		$is_json_ld = 'application/ld+json' === $essence;
		if ( 'application/json' !== $essence && '+json' !== substr( $essence, -5 ) ) {
			return null;
		}

		if ( '' === trim( $body ) ) {
			return __( 'empty body where a JSON document was expected', 'globetrotters-ai-presence' );
		}
		$decoded = json_decode( $body );
		// Read before anything else runs: __() below can reach gettext filters,
		// and a JSON call in one would reset the error this message reports.
		$json_error = JSON_ERROR_NONE === json_last_error() ? '' : json_last_error_msg();
		if ( '' !== $json_error ) {
			/* translators: %s: the JSON parser's error message. */
			return sprintf( __( 'not valid JSON: %s', 'globetrotters-ai-presence' ), $json_error );
		}

		if ( $decoded instanceof stdClass ) {
			return null;
		}
		if ( $is_json_ld && is_array( $decoded ) && array() !== $decoded
			&& array() === array_filter( $decoded, static fn( $node ): bool => ! $node instanceof stdClass ) ) {
			return null;
		}

		return $is_json_ld
			? __( 'not a JSON-LD object or list of node objects', 'globetrotters-ai-presence' )
			: __( 'not a JSON object', 'globetrotters-ai-presence' );
	}

	/**
	 * Canonical content hash over the required files.
	 *
	 * Mirrors the backend ``canonical_hash``: sha256 over sorted
	 * ``path \0 sha256(body) \0`` triples, excluding the version marker.
	 *
	 * @param array<string, string> $files Apex-relative path → body.
	 */
	private function content_hash( array $files ): string {
		ksort( $files, SORT_STRING );
		$parts = '';
		foreach ( $files as $path => $body ) {
			// Raw (binary) inner digest to match the backend's
			// hashlib.sha256(body).digest(); a hex digest here would never
			// match upstream. SORT_STRING mirrors Python's sorted().
			$parts .= $path . "\0" . hash( 'sha256', $body, true ) . "\0";
		}
		return hash( 'sha256', $parts );
	}

	/**
	 * Why a website URL that is not https is refused.
	 */
	public static function insecure_url_message(): string {
		return __( 'The Globetrotters website URL must be an https:// URL; nothing was fetched.', 'globetrotters-ai-presence' );
	}

	/**
	 * Record a failed run in state and return the result.
	 *
	 * @param string[] $errors Error messages.
	 */
	private function fail( array $errors ): SyncResult {
		$this->options->update_state( array( 'last_error' => implode( '; ', $errors ) ) );
		return new SyncResult( false, false, $this->cache->version(), $errors );
	}

	/**
	 * Human-readable failure line for a single path.
	 *
	 * @param string $path   Apex-relative path.
	 * @param string $reason Transport message or HTTP status.
	 */
	private function describe_failure( string $path, string $reason ): string {
		/* translators: 1: file path, 2: HTTP status or transport error. */
		return sprintf( __( 'Failed to fetch /%1$s (%2$s).', 'globetrotters-ai-presence' ), $path, $reason );
	}
}
