<?php
/**
 * The apex served set: files, aliases and the relations naming them.
 *
 * @package Globetrotters\AiPresence
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Serving;

use Globetrotters\AiPresence\Analytics\PageViewCounter;
use stdClass;

/**
 * What this install serves at the apex: the files and their Content-Types, in
 * served order, the alias spellings answered with a file's bytes, the homepage
 * ``Link`` relations and the API catalog relations.
 *
 * The Globetrotters backend owns these tables and publishes them as ``served``
 * on the origin version marker (origin marker contract § ``served``,
 * ``schemaVersion`` 1). The compiled tables ({@see ContentTypes::MAP},
 * {@see ContentTypes::ALIASES}, {@see LinkHeader::RELS}, {@see ApiCatalog::RELS})
 * stay as the floor: a marker without ``served``, with a ``schemaVersion`` this
 * plugin does not know, or with a member of the wrong shape changes nothing.
 *
 * The sync parses the marker, adds the files it keeps until the origin answers
 * 404 for them ({@see with_kept()}), and stores the result in ``gtaip_state``
 * as JSON. Each request reads it back through the same validation
 * ({@see from_stored()}), so a value written by ``wp option update`` is held to
 * the marker's rules too. Nothing stored means the compiled floor.
 *
 * The origin is untrusted input (``website_url``), and every path it lists
 * becomes a route on a site we do not own, so a path is held to the contract's
 * grammar *and* refused when it collides with WordPress's own routes or could
 * be one of its permalinks (no dot in its last segment, outside
 * ``.well-known/``), this plugin's generated files, or a file that vouches for
 * the domain (ownership proofs, app and identity links). A Content-Type is
 * likewise held to the contract's grammar and limited to the inert text and
 * JSON types the artefacts use: an HTML, XML, SVG or script type served on the
 * customer's origin would run in its security context.
 */
final class ServedSet {

	/**
	 * The ``served.schemaVersion`` this plugin reads.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Most entries a member may carry before the whole ``served`` is ignored:
	 * every file is a fetch on every pull.
	 */
	public const MAX_ENTRIES = 64;

	/**
	 * Paths refused whatever the marker says (compared lower-cased): WordPress's
	 * own root files, this plugin's generated or special routes, and files that
	 * vouch for the domain itself — ownership proofs, app and identity links,
	 * security and mail policy. Serving any of them would grant the origin an
	 * authority over the customer's domain that the presence never needs.
	 */
	private const RESERVED_PATHS = array(
		'robots.txt',
		'sitemap.xml',
		'sitemap_index.xml',
		'favicon.ico',
		'.htaccess',
		'ads.txt',
		'app-ads.txt',
		'security.txt',
		'keybase.txt',
		'bingsiteauth.xml',
		ApiCatalog::PATH,
		Sitemap::PATH,
		ContentTypes::VERSION_MARKER,
		'.well-known/apple-app-site-association',
		'.well-known/apple-developer-merchantid-domain-association',
		'.well-known/assetlinks.json',
		'.well-known/change-password',
		'.well-known/did.json',
		'.well-known/did-configuration.json',
		'.well-known/gpc.json',
		'.well-known/host-meta',
		'.well-known/host-meta.json',
		'.well-known/keybase.txt',
		'.well-known/microsoft-identity-association.json',
		'.well-known/mta-sts.txt',
		'.well-known/nodeinfo',
		'.well-known/oauth-authorization-server',
		'.well-known/oauth-protected-resource',
		'.well-known/openid-configuration',
		'.well-known/openid-federation',
		'.well-known/passkey-endpoints',
		'.well-known/security.txt',
		'.well-known/webauthn',
		'.well-known/webfinger',
	);

	/**
	 * Path prefixes refused (compared lower-cased): ACME and CA domain
	 * validation, other domain-bound directories, and this plugin's own
	 * namespace (the page-view beacon).
	 */
	private const RESERVED_PREFIXES = array(
		'.well-known/acme-challenge/',
		'.well-known/pki-validation/',
		'.well-known/matrix/',
		'.well-known/openpgpkey/',
		'.well-known/globetrotters/',
	);

	/**
	 * RFC 9110 ``token``, for media types and parameter names.
	 */
	private const TOKEN = "[A-Za-z0-9!#$%&'*+.^_`|~-]+";

	/**
	 * The set in use for this request, or null for the compiled floor.
	 *
	 * @var self|null
	 */
	private static ?self $active = null;

	/**
	 * Reads the stored set on first use, or null.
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
	 * Path → Content-Type, in served order. Never the version marker.
	 *
	 * @var array<string, string>
	 */
	private array $files;

	/**
	 * Alias path → served path.
	 *
	 * @var array<string, string>
	 */
	private array $aliases;

	/**
	 * Homepage ``Link`` relations, in order: ``[path, rel]``.
	 *
	 * @var list<array{0:string, 1:string}>
	 */
	private array $link_rels;

	/**
	 * API catalog relations, in order: ``[path, rel, type]``.
	 *
	 * @var list<array{0:string, 1:string, 2:string}>
	 */
	private array $catalog_rels;

	/**
	 * Build a set from already validated tables.
	 *
	 * @param array<string, string>                     $files        Path → Content-Type.
	 * @param array<string, string>                     $aliases      Alias → served path.
	 * @param list<array{0:string, 1:string}>           $link_rels    ``[path, rel]``.
	 * @param list<array{0:string, 1:string, 2:string}> $catalog_rels ``[path, rel, type]``.
	 */
	private function __construct( array $files, array $aliases, array $link_rels, array $catalog_rels ) {
		$this->files        = $files;
		$this->aliases      = $aliases;
		$this->link_rels    = $link_rels;
		$this->catalog_rels = $catalog_rels;
	}

	/**
	 * The compiled floor.
	 */
	public static function compiled(): self {
		$files = ContentTypes::MAP;
		unset( $files[ ContentTypes::VERSION_MARKER ] );

		$link_rels = array();
		foreach ( LinkHeader::RELS as $path => $rel ) {
			$link_rels[] = array( $path, $rel );
		}
		$catalog_rels = array();
		foreach ( ApiCatalog::RELS as $path => list( $rel, $type ) ) {
			$catalog_rels[] = array( $path, $rel, $type );
		}

		return new self( $files, ContentTypes::ALIASES, $link_rels, $catalog_rels );
	}

	/**
	 * The set this request serves: the stored one, else the compiled floor.
	 */
	public static function current(): self {
		if ( null === self::$active && null !== self::$loader ) {
			$loader       = self::$loader;
			self::$loader = null;
			self::$active = self::from_stored( (string) $loader() );
		}
		if ( null !== self::$active ) {
			return self::$active;
		}
		if ( null === self::$floor ) {
			self::$floor = self::compiled();
		}
		return self::$floor;
	}

	/**
	 * Read the stored set lazily, on the first {@see current()} call.
	 *
	 * @param callable $loader Returns the stored JSON, or ''.
	 */
	public static function load_with( callable $loader ): void {
		self::$active = null;
		self::$loader = $loader;
	}

	/**
	 * Serve this set for the rest of the request (after a pull), or the
	 * compiled floor when null.
	 *
	 * @param self|null $set The set.
	 */
	public static function activate( ?self $set ): void {
		self::$active = $set;
		self::$loader = null;
	}

	/**
	 * The ``served`` member of a version marker body, or null when it is absent
	 * or unusable.
	 *
	 * @param string $marker Raw marker body.
	 */
	public static function from_marker( string $marker ): ?self {
		$decoded = json_decode( $marker );
		if ( ! $decoded instanceof stdClass || ! property_exists( $decoded, 'served' ) ) {
			return null;
		}
		return self::parse( $decoded->served );
	}

	/**
	 * A set stored by {@see to_json()}, or null.
	 *
	 * @param string $json Stored JSON, or ''.
	 */
	public static function from_stored( string $json ): ?self {
		return '' === $json ? null : self::parse( json_decode( $json ) );
	}

	/**
	 * Validate a decoded ``served`` member (objects as ``stdClass``).
	 *
	 * The wrong JSON type anywhere, an unknown ``schemaVersion`` or more than
	 * {@see MAX_ENTRIES} in a member ignores the whole member. A path or a
	 * value that has the right type but fails its grammar drops that entry
	 * only. A set left with no file is ignored too: a publish always lists some,
	 * and pulling nothing would leave the floor's files unrefreshed for good.
	 *
	 * @param mixed $served Decoded member.
	 */
	public static function parse( $served ): ?self {
		if ( ! $served instanceof stdClass ) {
			return null;
		}
		$members = get_object_vars( $served );
		if ( ( $members['schemaVersion'] ?? null ) !== self::SCHEMA_VERSION ) {
			return null;
		}

		$files_in   = self::string_map( $members['files'] ?? null );
		$aliases_in = self::string_map( $members['aliases'] ?? null );
		$link_in    = self::object_list( $members['linkRels'] ?? null, array( 'path', 'rel' ) );
		$catalog_in = self::object_list( $members['catalogRels'] ?? null, array( 'path', 'rel', 'type' ) );
		if ( null === $files_in || null === $aliases_in || null === $link_in || null === $catalog_in ) {
			return null;
		}

		$files = array();
		foreach ( $files_in as $path => $type ) {
			if ( self::is_servable_path( $path ) && self::is_content_type( $type ) ) {
				$files[ $path ] = $type;
			}
		}
		if ( array() === $files ) {
			return null;
		}

		$aliases = array();
		foreach ( $aliases_in as $alias => $target ) {
			if ( isset( $files[ $target ] ) && ! isset( $files[ $alias ] ) && self::is_servable_path( $alias, true ) ) {
				$aliases[ $alias ] = $target;
			}
		}

		$link_rels = array();
		foreach ( $link_in as $entry ) {
			list( $path, $rel ) = $entry;
			if ( self::is_rel( $rel ) && ( ApiCatalog::PATH === $path || self::is_servable_path( $path ) ) ) {
				$link_rels[] = array( $path, $rel );
			}
		}

		$catalog_rels = array();
		foreach ( $catalog_in as $entry ) {
			list( $path, $rel, $type ) = $entry;
			// ``anchor`` and ``item`` are the linkset entry's own members.
			if ( self::is_rel( $rel ) && 'anchor' !== $rel && 'item' !== $rel
				&& self::is_servable_path( $path ) && self::is_content_type( $type ) ) {
				$catalog_rels[] = array( $path, $rel, $type );
			}
		}

		return new self( $files, $aliases, $link_rels, $catalog_rels );
	}

	/**
	 * This set plus the files the sync keeps until the origin answers 404 for
	 * them, after the listed ones, with the aliases ``$previous`` gave them.
	 *
	 * @param array<string, string> $kept     Path → Content-Type, kept from ``$previous``.
	 * @param self                  $previous The set the kept files were served under.
	 */
	public function with_kept( array $kept, self $previous ): self {
		$files = $this->files;
		foreach ( $kept as $path => $type ) {
			if ( ! isset( $files[ $path ] ) ) {
				$files[ $path ] = $type;
			}
		}
		$aliases = $this->aliases;
		foreach ( $previous->aliases as $alias => $target ) {
			if ( isset( $kept[ $target ] ) && ! isset( $aliases[ $alias ] ) && ! isset( $files[ $alias ] ) ) {
				$aliases[ $alias ] = $target;
			}
		}
		return new self( $files, $aliases, $this->link_rels, $this->catalog_rels );
	}

	/**
	 * The set as stored in ``gtaip_state``: the marker's own shape.
	 */
	public function to_json(): string {
		$link_rels = array();
		foreach ( $this->link_rels as list( $path, $rel ) ) {
			$link_rels[] = array(
				'path' => $path,
				'rel'  => $rel,
			);
		}
		$catalog_rels = array();
		foreach ( $this->catalog_rels as list( $path, $rel, $type ) ) {
			$catalog_rels[] = array(
				'path' => $path,
				'rel'  => $rel,
				'type' => $type,
			);
		}

		return (string) wp_json_encode(
			array(
				'schemaVersion' => self::SCHEMA_VERSION,
				'files'         => (object) $this->files,
				'aliases'       => (object) $this->aliases,
				'linkRels'      => $link_rels,
				'catalogRels'   => $catalog_rels,
			),
			JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Path → Content-Type, in served order.
	 *
	 * @return array<string, string>
	 */
	public function files(): array {
		return $this->files;
	}

	/**
	 * Alias path → served path.
	 *
	 * @return array<string, string>
	 */
	public function aliases(): array {
		return $this->aliases;
	}

	/**
	 * Homepage ``Link`` relations, in order.
	 *
	 * @return list<array{0:string, 1:string}>
	 */
	public function link_rels(): array {
		return $this->link_rels;
	}

	/**
	 * API catalog relations, in order.
	 *
	 * @return list<array{0:string, 1:string, 2:string}>
	 */
	public function catalog_rels(): array {
		return $this->catalog_rels;
	}

	/**
	 * Whether a path may be served: the contract's grammar (``/``-separated
	 * segments of ``[A-Za-z0-9._-]``, no leading ``/``, no ``.`` or ``..``
	 * segment, a trailing ``/`` only on an alias) and no collision with a route
	 * this plugin must leave alone.
	 *
	 * @param string $path     Apex-relative path.
	 * @param bool   $is_alias Whether a trailing ``/`` is allowed.
	 */
	public static function is_servable_path( string $path, bool $is_alias = false ): bool {
		$bare = $is_alias && '/' === substr( $path, -1 ) ? substr( $path, 0, -1 ) : $path;
		if ( 1 !== preg_match( '#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#D', $bare ) ) {
			return false;
		}

		$segments = explode( '/', strtolower( $bare ) );
		foreach ( $segments as $segment ) {
			// ``.php`` anywhere is WordPress's (``xmlrpc.php``, ``wp-login.php``,
			// a plugin's entry point), as is every ``wp-`` root (``wp-admin``,
			// ``wp-json``, ``wp-content``, ``wp-includes``, ``wp-sitemap.xml``).
			if ( '.' === $segment || '..' === $segment || '.php' === substr( $segment, -4 ) ) {
				return false;
			}
		}
		if ( 0 === strpos( $segments[0], 'wp-' ) ) {
			return false;
		}
		// Router answers before WordPress resolves the request, so a path that
		// could be a permalink (``pricing``, ``blog/a-post``) would replace one
		// of the customer's pages. WordPress slugs never carry a dot
		// (``sanitize_title()`` strips it), so a file needs one in its last
		// segment, unless it sits under ``.well-known/``, which no page does.
		if ( false === strpos( (string) end( $segments ), '.' ) && '.well-known' !== $segments[0] ) {
			return false;
		}

		$lower = strtolower( $path );
		if ( in_array( $lower, self::RESERVED_PATHS, true ) ) {
			return false;
		}
		foreach ( self::RESERVED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $lower . '/', $prefix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a Content-Type may be served: ``type/subtype`` with optional
	 * ``; param=value`` parameters, of an inert type (``text/plain``,
	 * ``text/markdown``, ``application/json`` or ``application/*+json``).
	 *
	 * @param string $type Content-Type value.
	 */
	public static function is_content_type( string $type ): bool {
		$token  = self::TOKEN;
		$value  = '(?:' . $token . '|"[^"\\\\\r\n]*")';
		$syntax = '@^(' . $token . '/' . $token . ')(?:[ \t]*;[ \t]*' . $token . '=' . $value . ')*$@D';
		if ( 1 !== preg_match( $syntax, $type, $match ) ) {
			return false;
		}
		$essence = strtolower( $match[1] );
		return in_array( $essence, array( 'text/plain', 'text/markdown', 'application/json' ), true )
			|| 1 === preg_match( '@^application/[a-z0-9!#$&^_.-]+\+json$@D', $essence );
	}

	/**
	 * Whether a relation type is printable in a ``Link`` header and a linkset.
	 *
	 * @param string $rel Relation type.
	 */
	private static function is_rel( string $rel ): bool {
		return 1 === preg_match( '#^[A-Za-z0-9._-]+$#D', $rel );
	}

	/**
	 * A JSON object of strings as a PHP map, or null when it is not one.
	 *
	 * @param mixed $value Decoded value.
	 * @return array<string, string>|null
	 */
	private static function string_map( $value ): ?array {
		// ``[]`` is PHP's own spelling of an empty map.
		if ( array() === $value ) {
			return array();
		}
		if ( ! $value instanceof stdClass ) {
			return null;
		}
		$vars = get_object_vars( $value );
		if ( count( $vars ) > self::MAX_ENTRIES ) {
			return null;
		}
		$map = array();
		foreach ( $vars as $key => $item ) {
			if ( ! is_string( $item ) ) {
				return null;
			}
			$map[ (string) $key ] = $item;
		}
		return $map;
	}

	/**
	 * A JSON list of objects with the given string members, as tuples, or null
	 * when it is not one.
	 *
	 * @param mixed    $value   Decoded value.
	 * @param string[] $members Member names, in tuple order.
	 * @return list<list<string>>|null
	 */
	private static function object_list( $value, array $members ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_ENTRIES ) {
			return null;
		}
		$list = array();
		foreach ( $value as $entry ) {
			if ( ! $entry instanceof stdClass ) {
				return null;
			}
			$tuple = array();
			foreach ( $members as $member ) {
				if ( ! isset( $entry->$member ) || ! is_string( $entry->$member ) ) {
					return null;
				}
				$tuple[] = $entry->$member;
			}
			$list[] = $tuple;
		}
		return $list;
	}
}
