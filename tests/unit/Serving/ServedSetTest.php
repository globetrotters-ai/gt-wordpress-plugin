<?php
/**
 * @package Globetrotters\AiPresence\Tests
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Tests\Unit\Serving;

use Brain\Monkey\Functions;
use Globetrotters\AiPresence\Serving\ApiCatalog;
use Globetrotters\AiPresence\Serving\ContentTypes;
use Globetrotters\AiPresence\Serving\LinkHeader;
use Globetrotters\AiPresence\Serving\ServedSet;
use Globetrotters\AiPresence\Tests\TestCase;

/**
 * The ``served`` member of the origin version marker (origin marker contract
 * § ``served``), read over the compiled floor.
 *
 * @covers \Globetrotters\AiPresence\Serving\ServedSet
 * @covers \Globetrotters\AiPresence\Serving\ContentTypes
 */
final class ServedSetTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
	}

	/**
	 * A ``served`` member shaped like the backend renders it, plus a file the
	 * compiled tables do not know.
	 *
	 * @return array<string, mixed>
	 */
	public static function served(): array {
		return array(
			'schemaVersion' => 1,
			'files'         => array(
				'llms.txt'           => 'text/plain; charset=utf-8',
				'ai.json'            => 'application/json; charset=utf-8',
				'.well-known/new.json' => 'application/json; charset=utf-8',
				'AGENTS.md'          => 'text/markdown; charset=utf-8',
			),
			'aliases'       => array( 'agents.md' => 'AGENTS.md' ),
			'linkRels'      => array(
				array(
					'path' => '.well-known/api-catalog',
					'rel'  => 'api-catalog',
				),
				array(
					'path' => 'llms.txt',
					'rel'  => 'service-doc',
				),
				array(
					'path' => '.well-known/new.json',
					'rel'  => 'new',
				),
			),
			'catalogRels'   => array(
				array(
					'path' => 'llms.txt',
					'rel'  => 'service-doc',
					'type' => 'text/plain',
				),
				array(
					'path' => '.well-known/new.json',
					'rel'  => 'service-desc',
					'type' => 'application/json',
				),
			),
		);
	}

	/**
	 * A marker body carrying ``$served``.
	 *
	 * @param mixed $served The ``served`` member.
	 */
	public static function marker( $served ): string {
		return (string) json_encode(
			array(
				'generator' => 'globetrotters-apex-origin',
				'version'   => '2026-12-03-120000',
				'served'    => $served,
			)
		);
	}

	public function test_reads_every_member_in_order(): void {
		$set = ServedSet::from_marker( self::marker( self::served() ) );

		$this->assertNotNull( $set );
		$this->assertSame( self::served()['files'], $set->files() );
		$this->assertSame( array( 'llms.txt', 'ai.json', '.well-known/new.json', 'AGENTS.md' ), array_keys( $set->files() ) );
		$this->assertSame( array( 'agents.md' => 'AGENTS.md' ), $set->aliases() );
		$this->assertSame(
			array( array( '.well-known/api-catalog', 'api-catalog' ), array( 'llms.txt', 'service-doc' ), array( '.well-known/new.json', 'new' ) ),
			$set->link_rels()
		);
		$this->assertSame(
			array( array( 'llms.txt', 'service-doc', 'text/plain' ), array( '.well-known/new.json', 'service-desc', 'application/json' ) ),
			$set->catalog_rels()
		);
	}

	public function test_a_marker_without_served_reads_as_none(): void {
		$this->assertNull( ServedSet::from_marker( '{"version":"v1"}' ) );
		$this->assertNull( ServedSet::from_marker( 'not json' ) );
		$this->assertNull( ServedSet::from_stored( '' ) );
	}

	/**
	 * Any member of the wrong shape ignores the whole of ``served``.
	 *
	 * @dataProvider malformed_provider
	 * @param mixed $served A malformed ``served`` member.
	 */
	public function test_a_malformed_served_is_ignored_whole( $served ): void {
		$this->assertNull( ServedSet::from_marker( self::marker( $served ) ) );
	}

	/**
	 * @return array<string, array{0:mixed}>
	 */
	public static function malformed_provider(): array {
		$cases = array(
			'not an object'           => array( array( 1, 2 ) ),
			'a string'                => array( 'served' ),
		);
		$with  = static function ( string $key, $value ): array {
			$served         = self::served();
			$served[ $key ] = $value;
			return array( $served );
		};
		$without = static function ( string $key ): array {
			$served = self::served();
			unset( $served[ $key ] );
			return array( $served );
		};

		$cases['unknown schemaVersion']    = $with( 'schemaVersion', 2 );
		$cases['schemaVersion as string']  = $with( 'schemaVersion', '1' );
		$cases['no schemaVersion']         = $without( 'schemaVersion' );
		$cases['no files']                 = $without( 'files' );
		$cases['no aliases']               = $without( 'aliases' );
		$cases['no linkRels']              = $without( 'linkRels' );
		$cases['no catalogRels']           = $without( 'catalogRels' );
		$cases['files as a list']          = $with( 'files', array( 'llms.txt' ) );
		$cases['a non-string type']        = $with( 'files', array( 'llms.txt' => 1 ) );
		$cases['aliases as a string']      = $with( 'aliases', 'agents.md' );
		$cases['linkRels as an object']    = $with( 'linkRels', array( 'llms.txt' => 'service-doc' ) );
		$cases['a linkRel without rel']    = $with( 'linkRels', array( array( 'path' => 'llms.txt' ) ) );
		$cases['a catalogRel without type'] = $with(
			'catalogRels',
			array(
				array(
					'path' => 'llms.txt',
					'rel'  => 'service-doc',
				),
			)
		);
		$cases['too many files']           = $with(
			'files',
			array_fill_keys( array_map( static fn( int $i ): string => "f$i.json", range( 0, ServedSet::MAX_ENTRIES ) ), 'application/json' )
		);
		$cases['no file left']             = $with( 'files', array( 'wp-login.php' => 'text/plain' ) );

		return $cases;
	}

	/**
	 * A path or a type failing its check drops that entry, never the rest.
	 *
	 * @dataProvider rejected_path_provider
	 */
	public function test_a_rejected_path_is_dropped_and_the_rest_kept( string $path ): void {
		$served                   = self::served();
		$served['files'][ $path ] = 'application/json';
		$served['linkRels'][]     = array(
			'path' => $path,
			'rel'  => 'x',
		);

		$set = ServedSet::from_marker( self::marker( $served ) );

		$this->assertNotNull( $set );
		$this->assertArrayNotHasKey( $path, $set->files() );
		$this->assertSame( self::served()['files'], $set->files() );
		// The generated catalog is a file nobody may list, and a Link target.
		$this->assertCount( ApiCatalog::PATH === $path ? 4 : 3, $set->link_rels() );
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public static function rejected_path_provider(): array {
		return array(
			'leading slash'        => array( '/llms2.txt' ),
			'empty segment'        => array( 'a//b.json' ),
			'dot segment'          => array( 'a/./b.json' ),
			'dot-dot segment'      => array( '../b.json' ),
			'trailing slash'       => array( 'dir/' ),
			'query'                => array( 'a.json?x=1' ),
			'space'                => array( 'a b.json' ),
			'unicode'              => array( 'é.json' ),
			'wp-admin'             => array( 'wp-admin/admin.json' ),
			'wp-json'              => array( 'wp-json/wp/v2' ),
			'wp-content'           => array( 'wp-content/uploads/a.json' ),
			'wp-includes'          => array( 'wp-includes/a.json' ),
			'wp-login.php'         => array( 'wp-login.php' ),
			'xmlrpc.php'           => array( 'xmlrpc.php' ),
			'any php'              => array( 'a/index.PHP' ),
			'core sitemap'         => array( 'wp-sitemap.xml' ),
			'robots.txt'           => array( 'robots.txt' ),
			'sitemap.xml'          => array( 'sitemap.xml' ),
			'acme challenge'       => array( '.well-known/acme-challenge/token' ),
			'beacon namespace'     => array( '.well-known/globetrotters/pv' ),
			'generated catalog'    => array( ApiCatalog::PATH ),
			'generated sitemap'    => array( 'ai-sitemap.xml' ),
			'the version marker'   => array( ContentTypes::VERSION_MARKER ),
			'a page slug'          => array( 'pricing' ),
			'a nested permalink'   => array( 'blog/a-post' ),
			'app links'            => array( '.well-known/assetlinks.json' ),
			'universal links'      => array( '.well-known/apple-app-site-association' ),
			'openid'               => array( '.well-known/openid-configuration' ),
			'security.txt'         => array( '.well-known/security.txt' ),
			'matrix'               => array( '.well-known/matrix/server' ),
			'root keybase'         => array( 'keybase.txt' ),
		);
	}

	/**
	 * @dataProvider rejected_type_provider
	 */
	public function test_a_rejected_content_type_drops_its_file( string $type ): void {
		$served                           = self::served();
		$served['files']['extra.json'] = $type;

		$set = ServedSet::from_marker( self::marker( $served ) );

		$this->assertNotNull( $set );
		$this->assertArrayNotHasKey( 'extra.json', $set->files() );
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public static function rejected_type_provider(): array {
		return array(
			'no subtype'        => array( 'application' ),
			'header injection'  => array( "text/plain\r\nSet-Cookie: a=b" ),
			'bare parameter'    => array( 'text/plain; charset' ),
			'html'              => array( 'text/html; charset=utf-8' ),
			'svg'               => array( 'image/svg+xml' ),
			'xml'               => array( 'application/xml' ),
			'script'            => array( 'text/javascript' ),
		);
	}

	public function test_accepts_the_contract_type_grammar(): void {
		$this->assertTrue( ServedSet::is_content_type( 'application/json' ) );
		$this->assertTrue( ServedSet::is_content_type( 'application/ld+json; charset=utf-8' ) );
		$this->assertTrue( ServedSet::is_content_type( 'application/linkset+json' ) );
		$this->assertTrue( ServedSet::is_content_type( 'text/markdown;charset=utf-8; variant="GFM"' ) );
	}

	public function test_an_alias_alone_may_end_with_a_slash(): void {
		$served            = self::served();
		$served['aliases'] = array(
			'.well-known/skills/' => 'AGENTS.md',
			'.well-known/skills'  => 'AGENTS.md',
			'skills'     => 'AGENTS.md',
			'orphan'     => 'missing.json',
			'llms.txt'   => 'AGENTS.md',
			'wp-admin/'  => 'AGENTS.md',
		);

		$set = ServedSet::from_marker( self::marker( $served ) );

		$this->assertNotNull( $set );
		$this->assertSame(
			array(
				'.well-known/skills/' => 'AGENTS.md',
				'.well-known/skills'  => 'AGENTS.md',
			),
			$set->aliases()
		);
	}

	public function test_a_well_known_path_needs_no_dot(): void {
		$this->assertTrue( ServedSet::is_servable_path( '.well-known/agent-skills', true ) );
		$this->assertTrue( ServedSet::is_servable_path( 'dir/file.json' ) );
		$this->assertFalse( ServedSet::is_servable_path( 'dir/file' ) );
	}

	public function test_a_relation_that_cannot_be_printed_is_dropped(): void {
		$served                  = self::served();
		$served['linkRels'][]    = array(
			'path' => 'llms.txt',
			'rel'  => 'a"; rel="b',
		);
		$served['catalogRels'][] = array(
			'path' => 'llms.txt',
			'rel'  => 'anchor',
			'type' => 'text/plain',
		);

		$set = ServedSet::from_marker( self::marker( $served ) );

		$this->assertNotNull( $set );
		$this->assertCount( 3, $set->link_rels() );
		$this->assertCount( 2, $set->catalog_rels() );
	}

	public function test_the_stored_form_reads_back_the_same_set(): void {
		$set = ServedSet::from_marker( self::marker( self::served() ) );
		$this->assertNotNull( $set );

		$this->assertEquals( $set, ServedSet::from_stored( $set->to_json() ) );
	}

	public function test_the_compiled_floor_is_the_compiled_tables(): void {
		$floor = ServedSet::compiled();

		$this->assertArrayNotHasKey( ContentTypes::VERSION_MARKER, $floor->files() );
		$this->assertSame( array_keys( ContentTypes::MAP ), array_merge( array_keys( $floor->files() ), array( ContentTypes::VERSION_MARKER ) ) );
		$this->assertSame( ContentTypes::ALIASES, $floor->aliases() );
		$this->assertSame( array_keys( LinkHeader::RELS ), array_column( $floor->link_rels(), 0 ) );
		$this->assertSame( array_keys( ApiCatalog::RELS ), array_column( $floor->catalog_rels(), 0 ) );
		// The floor passes its own validation.
		$this->assertEquals( $floor, ServedSet::from_stored( $floor->to_json() ) );
	}

	public function test_content_types_follow_the_active_set(): void {
		ServedSet::load_with( fn(): string => (string) ServedSet::from_marker( self::marker( self::served() ) )->to_json() );

		$this->assertTrue( ContentTypes::has( '.well-known/new.json' ) );
		$this->assertFalse( ContentTypes::has( 'schema.json' ) );
		$this->assertSame( 'application/json; charset=utf-8', ContentTypes::for_path( '.well-known/new.json' ) );
		$this->assertSame( 'AGENTS.md', ContentTypes::resolve( 'agents.md' ) );
		$this->assertNull( ContentTypes::resolve( '.well-known/agent-skills' ) );
		$this->assertSame(
			array( 'llms.txt', 'ai.json', '.well-known/new.json', 'AGENTS.md', ContentTypes::VERSION_MARKER ),
			ContentTypes::paths()
		);
		$this->assertTrue( ContentTypes::has( ContentTypes::VERSION_MARKER ) );
	}

	public function test_an_unusable_stored_set_reads_as_the_floor(): void {
		ServedSet::load_with( fn(): string => '{"schemaVersion":2}' );

		$this->assertEquals( ServedSet::compiled(), ServedSet::current() );
		$this->assertTrue( ContentTypes::has( 'schema.json' ) );
	}
}
