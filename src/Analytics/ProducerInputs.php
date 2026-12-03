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
	 * Patterns ready for ``preg_match``, by the document's key.
	 *
	 * @var array<string, string>
	 */
	private array $patterns;

	/**
	 * Asset extensions, as a set.
	 *
	 * @var array<string, true>
	 */
	private array $extensions;

	/**
	 * Skipped path prefixes.
	 *
	 * @var string[]
	 */
	private array $prefixes;

	/**
	 * Limits, by the document's key.
	 *
	 * @var array<string, int>
	 */
	private array $limits;

	/**
	 * Build from validated members: {@see parse_capture()} and
	 * {@see parse_limits()} output, each laid over the compiled values.
	 *
	 * @param array<string, mixed> $capture Validated ``capture``.
	 * @param array<string, int>   $limits  Validated ``limits``.
	 */
	private function __construct( array $capture, array $limits ) {
		$this->patterns = array();
		foreach ( self::PATTERNS as $key => $compiled ) {
			$this->patterns[ $key ] = '/' . ( $capture[ $key ] ?? $compiled ) . '/i';
		}
		$this->extensions = array_fill_keys( $capture['assetExtensions'] ?? self::ASSET_EXTENSIONS, true );
		$this->prefixes   = $capture['skippedPrefixes'] ?? self::SKIPPED_PREFIXES;
		$this->limits     = array_merge( self::LIMITS, $limits );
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
	 * unreadable, or fetched {@see ProducerInputsStore::STALE_AFTER_SECONDS} ago
	 * or more. Its members are validated again: ``wp option update`` bypasses
	 * the sync.
	 *
	 * @param mixed $stored Stored record.
	 * @param int   $now    Unix time.
	 */
	public static function from_stored( $stored, int $now ): self {
		$fetched_at = is_array( $stored ) ? ( $stored['fetched_at'] ?? null ) : null;
		if ( is_string( $fetched_at ) && ctype_digit( $fetched_at ) ) {
			$fetched_at = (int) $fetched_at;
		}
		if (
			! is_int( $fetched_at )
			|| $fetched_at <= 0
			|| $now - $fetched_at >= ProducerInputsStore::STALE_AFTER_SECONDS
		) {
			return self::compiled();
		}
		return new self( self::parse_capture( $stored['capture'] ?? null ), self::parse_limits( $stored['limits'] ?? null ) );
	}

	/**
	 * Validate the ``capture`` member of a ranges document. Only the members
	 * that pass are returned; the caller keeps the compiled value of the rest.
	 *
	 * - A pattern must be a string that fully matches {@see PATTERN_GRAMMAR}
	 *   and compiles.
	 * - ``assetExtensions`` entries must match {@see EXTENSION_GRAMMAR};
	 *   ``skippedPrefixes`` entries must be strings starting with ``/``. A bad
	 *   entry is skipped, the first {@see MAX_LIST_ENTRIES} good ones are kept,
	 *   and a list with none left (or not a list) keeps the compiled one.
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
		$extensions = self::parse_list(
			$value['assetExtensions'] ?? null,
			static fn( string $entry ): bool => 1 === preg_match( self::EXTENSION_GRAMMAR, $entry )
		);
		if ( array() !== $extensions ) {
			$capture['assetExtensions'] = $extensions;
		}
		$prefixes = self::parse_list(
			$value['skippedPrefixes'] ?? null,
			static fn( string $entry ): bool => '' !== $entry && '/' === $entry[0]
		);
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
		return 1 === preg_match( $this->patterns['siteBotPattern'], $ua );
	}

	/**
	 * Whether a User-Agent carries a marker the page-view counter never counts.
	 *
	 * @param string $ua User-Agent.
	 */
	public function matches_page_view_bot( string $ua ): bool {
		return 1 === preg_match( $this->patterns['pageViewBotPattern'], $ua );
	}

	/**
	 * Whether a User-Agent names an AI-driven browser.
	 *
	 * @param string $ua User-Agent.
	 */
	public function matches_ai_browser( string $ua ): bool {
		return 1 === preg_match( $this->patterns['aiBrowserPattern'], $ua );
	}

	/**
	 * Whether a path's last segment has an asset extension, case aside.
	 *
	 * @param string $path Request path.
	 */
	public function is_asset_path( string $path ): bool {
		$segment = substr( $path, (int) strrpos( $path, '/' ) );
		$dot     = strrpos( $segment, '.' );
		return false !== $dot && isset( $this->extensions[ strtolower( substr( $segment, $dot + 1 ) ) ] );
	}

	/**
	 * Whether a path is a skipped prefix, or under one.
	 *
	 * @param string $path Request path.
	 */
	public function is_skipped_path( string $path ): bool {
		foreach ( $this->prefixes as $prefix ) {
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
		return $this->patterns;
	}

	/**
	 * The asset extensions.
	 *
	 * @return string[]
	 */
	public function asset_extensions(): array {
		return array_keys( $this->extensions );
	}

	/**
	 * The skipped prefixes.
	 *
	 * @return string[]
	 */
	public function skipped_prefixes(): array {
		return $this->prefixes;
	}

	/**
	 * Validate a synced list: the first {@see MAX_LIST_ENTRIES} string entries
	 * that pass ``$valid``.
	 *
	 * @param mixed    $value Decoded list.
	 * @param callable $valid Entry check.
	 * @return string[]
	 */
	private static function parse_list( $value, callable $valid ): array {
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return array();
		}
		$kept = array();
		foreach ( $value as $entry ) {
			if ( is_string( $entry ) && $valid( $entry ) ) {
				$kept[] = $entry;
				if ( count( $kept ) >= self::MAX_LIST_ENTRIES ) {
					break;
				}
			}
		}
		return $kept;
	}
}
