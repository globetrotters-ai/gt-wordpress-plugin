<?php
/**
 * The capture lists and limits this request runs on.
 *
 * @package Globetrotters\AiPresence
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Analytics;

/**
 * The ``capture`` and ``limits`` members of the ``GET <ingest endpoint>/ranges``
 * document (ingest contract § "Producer inputs (v8)"), validated and laid over
 * the compiled values, which stay the floor.
 *
 * The gates stay here; only their inputs move. {@see SiteCapture} reads the
 * site bot pattern, the asset extensions and the skipped prefixes,
 * {@see PageViewCounter} the page-view bot and AI browser patterns and the
 * counter's limits, the flush and the buffer the batch, body, field and buffer
 * caps, the flush scheduler the interval.
 *
 * {@see ProducerInputsStore} keeps the synced copy. Each member is used only
 * while it was fetched less than {@see ProducerInputsStore::STALE_AFTER_SECONDS}
 * ago, and only what passes validation: a pattern outside the contract's
 * grammar keeps the compiled pattern, a bad list entry is skipped, a limit that
 * is not a positive integer keeps its compiled value, an unknown key is
 * ignored.
 *
 * Resolved once per request, on the first {@see current()} call, like
 * {@see \Globetrotters\AiPresence\Serving\ServedSet}.
 */
final class ProducerInputs {

	/**
	 * The site capture UA gate (contract v3), without delimiters.
	 */
	public const SITE_BOT_PATTERN = 'bot|crawl|spider|slurp|fetch|compatible;|gpt|claude|perplexity|python|curl|wget|go-http|headlesschrome|phantomjs';

	/**
	 * Obvious automation the page-view counter never counts. ``bot`` not
	 * preceded by ``cu``: CUBOT is an Android phone brand whose model names land
	 * in the UA, and its owners are people.
	 */
	public const PAGE_VIEW_BOT_PATTERN = '(?<!cu)bot|crawl|spider|slurp|fetch|python|curl|wget|go-http|headlesschrome|phantomjs|lighthouse|preview';

	/**
	 * A browser driven by an AI assistant (ChatGPT agent and Atlas, Comet,
	 * Perplexity, Claude): counted, in the ``ai_browser`` bucket.
	 */
	public const AI_BROWSER_PATTERN = 'chatgpt|oai-|comet|perplexity|claude';

	/**
	 * Static asset extensions, never a site page: the union of what the
	 * WordPress plugin and the Symfony bundle skipped.
	 */
	public const ASSET_EXTENSIONS = array( 'css', 'js', 'mjs', 'map', 'json', 'xml', 'txt', 'csv', 'rss', 'atom', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp3', 'mp4', 'webm', 'mov', 'ogg', 'wav', 'm4a', 'pdf', 'zip', 'gz', 'tgz', 'rar', '7z', 'wasm' );

	/**
	 * Paths never captured as a site page: the prefix itself, or the prefix
	 * followed by ``/``.
	 */
	public const SKIPPED_PREFIXES = array( '/.well-known' );

	/**
	 * The compiled limits, by the document's key. Where a plugin constant
	 * already held the number, it is the floor.
	 */
	public const LIMITS = array(
		'eventsPerBatch'            => IngestTransport::MAX_EVENTS_PER_BATCH,
		'siteEventsPerBatch'        => IngestTransport::MAX_EVENTS_PER_BATCH,
		'pageViewsPerBatch'         => IngestTransport::MAX_PAGE_VIEWS_PER_BATCH,
		'bodyBytes'                 => IngestTransport::MAX_BODY_BYTES,
		'compressedBodyBytes'       => IngestTransport::MAX_COMPRESSED_BODY_BYTES,
		'fieldChars'                => Event::MAX_FIELD_CHARS,
		'signatureChars'            => RequestSignature::MAX_CHARS,
		'batchesPerMinute'          => 60,
		'batchesPerMinutePerIp'     => 120,
		'pageViewCount'             => IngestTransport::MAX_PAGE_VIEW_COUNT,
		'pageViewAgeDays'           => IngestTransport::MAX_PAGE_VIEW_AGE_DAYS,
		'pageViewPathsPerDay'       => PageViewStore::MAX_PATHS_PER_DAY,
		'pageViewBodyBytes'         => PageViewCounter::MAX_BODY_BYTES,
		'pageViewsPerPathPerMinute' => PageViewCounter::MAX_PER_PATH_PER_MINUTE,
		'bufferEvents'              => EventBuffer::MAX_EVENTS,
		'bufferBytes'               => EventBuffer::MAX_BYTES,
		'flushIntervalSeconds'      => 15 * MINUTE_IN_SECONDS,
	);

	/**
	 * The contract's pattern subset, exactly: alternation of literals, each
	 * optionally behind a fixed negative lookbehind. It admits no ``/``, so a
	 * synced pattern can never close the delimiter it is wrapped in.
	 */
	public const PATTERN_GRAMMAR = '/^(?:\(\?<![a-z]+\))?[a-z0-9;-]+(?:\|(?:\(\?<![a-z]+\))?[a-z0-9;-]+)*$/D';

	/**
	 * An asset extension.
	 */
	public const EXTENSION_GRAMMAR = '/^[a-z0-9]{1,10}$/D';

	/**
	 * At most this many extensions, and as many prefixes, are kept.
	 */
	public const MAX_LIST_ENTRIES = 128;

	/**
	 * How far in the future a stored fetch time may be before the record is
	 * read as unusable.
	 */
	public const CLOCK_SKEW_SECONDS = 5 * MINUTE_IN_SECONDS;

	/**
	 * The pattern members, by the document's key.
	 */
	private const PATTERNS = array(
		'siteBotPattern'     => self::SITE_BOT_PATTERN,
		'pageViewBotPattern' => self::PAGE_VIEW_BOT_PATTERN,
		'aiBrowserPattern'   => self::AI_BROWSER_PATTERN,
	);

	/**
	 * The inputs this request runs on, once resolved.
	 *
	 * @var self|null
	 */
	private static ?self $active = null;

	/**
	 * Reads the stored record, until the first {@see current()} call.
	 *
	 * @var callable|null
	 */
	private static $loader = null;

	/**
	 * The compiled floor, built once.
	 *
	 * @var self|null
	 */
	private static ?self $floor = null;

	/**
	 * The stored ``capture`` member, not yet validated: each part is validated
	 * on its first use, so a human page load, which needs only the site bot
	 * pattern, pays for that one alone.
	 *
	 * @var array<string, mixed>
	 */
	private array $capture;

	/**
	 * Patterns ready for ``preg_match``, by the document's key, as resolved.
	 *
	 * @var array<string, string>
	 */
	private array $patterns = array();

	/**
	 * Asset extensions, as a set, once resolved.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $extensions = null;

	/**
	 * Skipped path prefixes, once resolved.
	 *
	 * @var string[]|null
	 */
	private ?array $prefixes = null;

	/**
	 * Limits, by the document's key.
	 *
	 * @var array<string, int>
	 */
	private array $limits;

	/**
	 * Build from a stored ``capture`` member (validated part by part on first
	 * use) and validated ``limits``, each laid over the compiled values.
	 *
	 * @param array<string, mixed> $capture Stored ``capture``, raw.
	 * @param array<string, int>   $limits  Validated ``limits``.
	 */
	private function __construct( array $capture, array $limits ) {
		$this->capture = $capture;
		$this->limits  = array_merge( self::LIMITS, $limits );
	}

	/**
	 * The compiled floor.
	 */
	public static function compiled(): self {
		if ( null === self::$floor ) {
			self::$floor = new self( array(), array() );
		}
		return self::$floor;
	}

	/**
	 * The inputs this request runs on: the stored members, else the compiled
	 * floor.
	 */
	public static function current(): self {
		if ( null === self::$active && null !== self::$loader ) {
			$loader       = self::$loader;
			self::$loader = null;
			self::$active = self::from_stored( $loader(), time() );
		}
		return self::$active ?? self::compiled();
	}

	/**
	 * Read the stored record lazily, on the first {@see current()} call.
	 *
	 * @param callable $loader Returns the stored record (``get_option`` value).
	 */
	public static function load_with( callable $loader ): void {
		self::$active = null;
		self::$loader = $loader;
	}

	/**
	 * Run on these inputs for the rest of the request (after a sync), or on
	 * the compiled floor when null.
	 *
	 * @param self|null $inputs The inputs.
	 */
	public static function activate( ?self $inputs ): void {
		self::$active = $inputs;
		self::$loader = null;
	}

	/**
	 * The inputs a stored record gives: the compiled floor when it is missing,
	 * unreadable, without a non-empty string ``version``, or fetched {@see ProducerInputsStore::STALE_AFTER_SECONDS} ago
	 * or more. Its members are validated again: ``wp option update`` bypasses
	 * the sync.
	 *
	 * @param mixed $stored Stored record.
	 * @param int   $now    Unix time.
	 */
	public static function from_stored( $stored, int $now ): self {
		// A record without its version is not one the sync wrote (a hand edit,
		// a damaged row): none of its members are used.
		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_string( $stored['version'] ) || '' === $stored['version'] ) {
			return self::compiled();
		}
		$fetched_at = $stored['fetched_at'] ?? null;
		if ( is_string( $fetched_at ) && ctype_digit( $fetched_at ) ) {
			$fetched_at = (int) $fetched_at;
		}
		if (
			! is_int( $fetched_at )
			|| $fetched_at <= 0
			// A fetch time in the future (clock skew between the process that
			// synced and this one, or a hand edit) would otherwise never age.
			|| $fetched_at > $now + self::CLOCK_SKEW_SECONDS
			|| $now - $fetched_at >= ProducerInputsStore::STALE_AFTER_SECONDS
		) {
			return self::compiled();
		}
		$capture = $stored['capture'] ?? null;
		return new self( is_array( $capture ) ? $capture : array(), self::parse_limits( $stored['limits'] ?? null ) );
	}

	/**
	 * Validate the ``capture`` member of a ranges document. Only the members
	 * that pass are returned; the caller keeps the compiled value of the rest.
	 *
	 * - A pattern must be a string that fully matches {@see PATTERN_GRAMMAR}
	 *   and compiles.
	 * - ``assetExtensions`` entries must match {@see EXTENSION_GRAMMAR};
	 *   ``skippedPrefixes`` entries must be strings starting with ``/``, and lose
	 *   any trailing slash (paths are matched with theirs folded, so
	 *   ``/members/`` could never match; ``/`` stays ``/``). A bad entry is
	 *   skipped, the first {@see MAX_LIST_ENTRIES} good ones are kept, and a
	 *   list with none left (or not a list) keeps the compiled one.
	 *
	 * @param mixed $value Decoded ``capture``.
	 * @return array<string, mixed>
	 */
	public static function parse_capture( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$capture = array();
		foreach ( array_keys( self::PATTERNS ) as $key ) {
			if ( self::is_pattern( $value[ $key ] ?? null ) ) {
				$capture[ $key ] = $value[ $key ];
			}
		}
		$extensions = self::parse_extensions( $value['assetExtensions'] ?? null );
		if ( array() !== $extensions ) {
			$capture['assetExtensions'] = $extensions;
		}
		$prefixes = self::parse_prefixes( $value['skippedPrefixes'] ?? null );
		if ( array() !== $prefixes ) {
			$capture['skippedPrefixes'] = $prefixes;
		}
		return $capture;
	}

	/**
	 * Validate the ``limits`` member of a ranges document: the known keys
	 * holding a positive integer. Anything else is left out, so the caller
	 * keeps its compiled value.
	 *
	 * @param mixed $value Decoded ``limits``.
	 * @return array<string, int>
	 */
	public static function parse_limits( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$limits = array();
		foreach ( array_keys( self::LIMITS ) as $key ) {
			if ( isset( $value[ $key ] ) && is_int( $value[ $key ] ) && $value[ $key ] > 0 ) {
				$limits[ $key ] = $value[ $key ];
			}
		}
		return $limits;
	}

	/**
	 * Whether a value is a pattern in the contract's subset that compiles.
	 *
	 * @param mixed $value Candidate.
	 */
	public static function is_pattern( $value ): bool {
		return is_string( $value )
			&& 1 === preg_match( self::PATTERN_GRAMMAR, $value )
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed compile is the answer, not a warning.
			&& false !== @preg_match( '/' . $value . '/i', '' );
	}

	/**
	 * Whether a User-Agent passes the site capture UA pattern.
	 *
	 * @param string $ua User-Agent.
	 */
	public function matches_site_bot( string $ua ): bool {
		return 1 === preg_match( $this->pattern( 'siteBotPattern' ), $ua );
	}

	/**
	 * Whether a User-Agent carries a marker the page-view counter never counts.
	 *
	 * @param string $ua User-Agent.
	 */
	public function matches_page_view_bot( string $ua ): bool {
		return 1 === preg_match( $this->pattern( 'pageViewBotPattern' ), $ua );
	}

	/**
	 * Whether a User-Agent names an AI-driven browser.
	 *
	 * @param string $ua User-Agent.
	 */
	public function matches_ai_browser( string $ua ): bool {
		return 1 === preg_match( $this->pattern( 'aiBrowserPattern' ), $ua );
	}

	/**
	 * Whether a path's last segment has an asset extension, case aside.
	 *
	 * @param string $path Request path.
	 */
	public function is_asset_path( string $path ): bool {
		$segment = substr( $path, (int) strrpos( $path, '/' ) );
		$dot     = strrpos( $segment, '.' );
		return false !== $dot && isset( $this->extension_set()[ strtolower( substr( $segment, $dot + 1 ) ) ] );
	}

	/**
	 * Whether a path is a skipped prefix, or under one.
	 *
	 * @param string $path Request path.
	 */
	public function is_skipped_path( string $path ): bool {
		foreach ( $this->skipped_prefixes() as $prefix ) {
			if ( $prefix === $path || 0 === strpos( $path, $prefix . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One limit, by the document's key.
	 *
	 * @param string $key Limit key, e.g. ``eventsPerBatch``.
	 */
	public function limit( string $key ): int {
		return $this->limits[ $key ];
	}

	/**
	 * The patterns, with delimiters (diagnostics and tests).
	 *
	 * @return array<string, string>
	 */
	public function patterns(): array {
		$patterns = array();
		foreach ( array_keys( self::PATTERNS ) as $key ) {
			$patterns[ $key ] = $this->pattern( $key );
		}
		return $patterns;
	}

	/**
	 * The asset extensions.
	 *
	 * @return string[]
	 */
	public function asset_extensions(): array {
		return array_keys( $this->extension_set() );
	}

	/**
	 * The skipped prefixes.
	 *
	 * @return string[]
	 */
	public function skipped_prefixes(): array {
		if ( null === $this->prefixes ) {
			$prefixes       = self::parse_prefixes( $this->capture['skippedPrefixes'] ?? null );
			$this->prefixes = array() === $prefixes ? self::SKIPPED_PREFIXES : $prefixes;
		}
		return $this->prefixes;
	}

	/**
	 * One pattern, delimited: the stored one when it validates, else the
	 * compiled one. Validated on first use only.
	 *
	 * @param string $key Pattern key, e.g. ``siteBotPattern``.
	 */
	private function pattern( string $key ): string {
		if ( ! isset( $this->patterns[ $key ] ) ) {
			$stored                 = $this->capture[ $key ] ?? null;
			$this->patterns[ $key ] = '/' . ( self::is_pattern( $stored ) ? $stored : self::PATTERNS[ $key ] ) . '/i';
		}
		return $this->patterns[ $key ];
	}

	/**
	 * The asset extensions as a set, validated on first use.
	 *
	 * @return array<string, true>
	 */
	private function extension_set(): array {
		if ( null === $this->extensions ) {
			$extensions       = self::parse_extensions( $this->capture['assetExtensions'] ?? null );
			$this->extensions = array_fill_keys( array() === $extensions ? self::ASSET_EXTENSIONS : $extensions, true );
		}
		return $this->extensions;
	}

	/**
	 * Validate a synced ``assetExtensions`` list.
	 *
	 * @param mixed $value Decoded list.
	 * @return string[]
	 */
	private static function parse_extensions( $value ): array {
		return self::parse_list(
			$value,
			static fn( string $entry ): ?string => 1 === preg_match( self::EXTENSION_GRAMMAR, $entry ) ? $entry : null
		);
	}

	/**
	 * Validate a synced ``skippedPrefixes`` list, folding trailing slashes.
	 *
	 * @param mixed $value Decoded list.
	 * @return string[]
	 */
	private static function parse_prefixes( $value ): array {
		return self::parse_list(
			$value,
			static function ( string $entry ): ?string {
				if ( '' === $entry || '/' !== $entry[0] ) {
					return null;
				}
				$folded = rtrim( $entry, '/' );
				return '' === $folded ? '/' : $folded;
			}
		);
	}

	/**
	 * Validate a synced list: the first {@see MAX_LIST_ENTRIES} string entries
	 * ``$valid`` accepts, in the form it returns.
	 *
	 * @param mixed    $value Decoded list.
	 * @param callable $valid Entry check: the kept form, or null to skip.
	 * @return string[]
	 */
	private static function parse_list( $value, callable $valid ): array {
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return array();
		}
		$kept = array();
		foreach ( $value as $entry ) {
			$entry = is_string( $entry ) ? $valid( $entry ) : null;
			if ( null !== $entry ) {
				$kept[] = $entry;
				if ( count( $kept ) >= self::MAX_LIST_ENTRIES ) {
					break;
				}
			}
		}
		return $kept;
	}
}
