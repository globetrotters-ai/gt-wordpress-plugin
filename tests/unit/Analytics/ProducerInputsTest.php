<?php
/**
 * @package Globetrotters\AiPresence\Tests
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Tests\Unit\Analytics;

use Globetrotters\AiPresence\Analytics\Event;
use Globetrotters\AiPresence\Analytics\FlushScheduler;
use Globetrotters\AiPresence\Analytics\IngestClient;
use Globetrotters\AiPresence\Analytics\PageViewCounter;
use Globetrotters\AiPresence\Analytics\ProducerInputs;
use Globetrotters\AiPresence\Analytics\ProducerInputsStore;
use Globetrotters\AiPresence\Analytics\RequestSignature;
use Globetrotters\AiPresence\Analytics\SiteCapture;
use Globetrotters\AiPresence\Tests\Support\ConformanceVectors;
use Globetrotters\AiPresence\Tests\Support\WpOptions;
use Globetrotters\AiPresence\Tests\TestCase;

/**
 * @covers \Globetrotters\AiPresence\Analytics\ProducerInputs
 * @covers \Globetrotters\AiPresence\Analytics\ProducerInputsStore
 */
final class ProducerInputsTest extends TestCase {

	use WpOptions;

	protected function setUp(): void {
		parent::setUp();
		$this->fake_wp_options();
	}

	public function test_the_compiled_floor_is_the_served_capture(): void {
		$served   = ConformanceVectors::section( 'captureGate' )['capture'];
		$compiled = ProducerInputs::compiled();

		$this->assertSame( $served['siteBotPattern'], ProducerInputs::SITE_BOT_PATTERN );
		$this->assertSame( $served['pageViewBotPattern'], ProducerInputs::PAGE_VIEW_BOT_PATTERN );
		$this->assertSame( $served['aiBrowserPattern'], ProducerInputs::AI_BROWSER_PATTERN );
		$this->assertSame( $served['assetExtensions'], $compiled->asset_extensions() );
		$this->assertSame( $served['skippedPrefixes'], $compiled->skipped_prefixes() );
	}

	public function test_the_served_capture_validates_whole(): void {
		$served = ConformanceVectors::section( 'captureGate' )['capture'];

		$this->assertSame( $served, ProducerInputs::parse_capture( $served ) );
	}

	public function test_the_compiled_limits_are_the_contracts(): void {
		$this->assertSame(
			array(
				'eventsPerBatch'            => 1000,
				'siteEventsPerBatch'        => 1000,
				'pageViewsPerBatch'         => 2000,
				'bodyBytes'                 => 262144,
				'compressedBodyBytes'       => 65536,
				'fieldChars'                => 512,
				'signatureChars'            => 1024,
				'batchesPerMinute'          => 60,
				'batchesPerMinutePerIp'     => 120,
				'pageViewCount'             => 10000000,
				'pageViewAgeDays'           => 7,
				'pageViewPathsPerDay'       => 2000,
				'pageViewBodyBytes'         => 1024,
				'pageViewsPerPathPerMinute' => 120,
				'bufferEvents'              => 5000,
				'bufferBytes'               => 524288,
				'flushIntervalSeconds'      => 900,
			),
			ProducerInputs::LIMITS
		);
	}

	/**
	 * @dataProvider bad_patterns
	 * @param mixed $pattern A pattern outside the contract's subset.
	 */
	public function test_a_bad_pattern_keeps_the_compiled_one( $pattern ): void {
		$inputs = $this->synced(
			array(
				'siteBotPattern'   => $pattern,
				'aiBrowserPattern' => 'newbrowser',
			)
		);

		$this->assertSame( '/' . ProducerInputs::SITE_BOT_PATTERN . '/i', $inputs->patterns()['siteBotPattern'] );
		$this->assertTrue( $inputs->matches_site_bot( 'GPTBot/1.2' ) );
		// The good member beside it is still used.
		$this->assertTrue( $inputs->matches_ai_browser( 'Mozilla/5.0 NewBrowser/1.0' ) );
		$this->assertFalse( $inputs->matches_ai_browser( 'Mozilla/5.0 Comet/1.0' ) );
	}

	/**
	 * @return array<string, array{0:mixed}>
	 */
	public static function bad_patterns(): array {
		return array(
			'does not compile'     => array( 'bot|(oops' ),
			'wildcard'             => array( '.*' ),
			'empty'                => array( '' ),
			'empty alternative'    => array( 'bot||curl' ),
			'upper case'           => array( 'Bot' ),
			'closes the delimiter' => array( 'bot/e' ),
			'positive lookbehind'  => array( '(?<=cu)bot' ),
			'not a string'         => array( array( 'bot' ) ),
			'null'                 => array( null ),
		);
	}

	public function test_a_lookbehind_pattern_is_kept_and_matched_case_insensitively(): void {
		$inputs = $this->synced( array( 'pageViewBotPattern' => '(?<!cu)bot|newcrawler' ) );

		$this->assertTrue( $inputs->matches_page_view_bot( 'NEWCRAWLER/2' ) );
		$this->assertTrue( $inputs->matches_page_view_bot( 'Discordbot/2.0' ) );
		$this->assertFalse( $inputs->matches_page_view_bot( 'Android 13; CUBOT KINGKONG 9' ) );
		// Synced, so the compiled ``lighthouse`` is gone.
		$this->assertFalse( $inputs->matches_page_view_bot( 'Chrome-Lighthouse' ) );
	}

	public function test_bad_extensions_are_skipped_and_at_most_128_kept(): void {
		$extensions = array( 'heic', 'HEIC', 'toolongextension', '', 'a.b', 42, null );
		for ( $i = 0; $i < 200; $i++ ) {
			$extensions[] = 'x' . $i;
		}

		$kept = $this->synced( array( 'assetExtensions' => $extensions ) )->asset_extensions();

		$this->assertCount( ProducerInputs::MAX_LIST_ENTRIES, $kept );
		$this->assertSame( array( 'heic', 'x0', 'x1' ), array_slice( $kept, 0, 3 ) );
		$this->assertSame( 'x126', end( $kept ) );
	}

	/**
	 * @dataProvider unusable_lists
	 * @param mixed $list An ``assetExtensions`` / ``skippedPrefixes`` value with nothing usable.
	 */
	public function test_a_list_with_nothing_usable_keeps_the_compiled_one( $list ): void {
		$inputs = $this->synced(
			array(
				'assetExtensions' => $list,
				'skippedPrefixes' => $list,
			)
		);

		$this->assertSame( ProducerInputs::ASSET_EXTENSIONS, $inputs->asset_extensions() );
		$this->assertSame( ProducerInputs::SKIPPED_PREFIXES, $inputs->skipped_prefixes() );
	}

	/**
	 * @return array<string, array{0:mixed}>
	 */
	public static function unusable_lists(): array {
		return array(
			'missing'      => array( null ),
			'a string'     => array( 'css' ),
			'an object'    => array( array( 'a' => 'css' ) ),
			'only bad'     => array( array( 'CSS', 'no-slash', 7 ) ),
			'empty'        => array( array() ),
		);
	}

	public function test_prefixes_must_start_with_a_slash_and_match_whole_segments(): void {
		$inputs = $this->synced( array( 'skippedPrefixes' => array( 'private', '/private', '/members/', '//' ) ) );

		// A trailing slash is folded, as the paths it is matched against are.
		$this->assertSame( array( '/private', '/members', '/' ), $inputs->skipped_prefixes() );
		$this->assertTrue( $inputs->is_skipped_path( '/members' ) );
		$this->assertTrue( $inputs->is_skipped_path( '/members/area' ) );
		$this->assertTrue( $inputs->is_skipped_path( '/' ), 'The root prefix is the homepage alone.' );
		$this->assertFalse( $inputs->is_skipped_path( '/visiter' ) );
		$this->assertTrue( $inputs->is_skipped_path( '/private' ) );
		$this->assertTrue( $inputs->is_skipped_path( '/private/area' ) );
		$this->assertFalse( $inputs->is_skipped_path( '/private-tours' ) );
		$this->assertFalse( $inputs->is_skipped_path( '/.well-known/x' ), 'Synced, so the compiled prefix is gone.' );
	}

	public function test_an_asset_is_the_last_segments_extension_case_aside(): void {
		$inputs = ProducerInputs::compiled();

		$this->assertTrue( $inputs->is_asset_path( '/style.css' ) );
		$this->assertTrue( $inputs->is_asset_path( '/media/Photo.JPG' ) );
		$this->assertTrue( $inputs->is_asset_path( '/app.wasm' ) );
		$this->assertFalse( $inputs->is_asset_path( '/v2.css/page' ) );
		$this->assertFalse( $inputs->is_asset_path( '/visiter' ) );
		$this->assertFalse( $inputs->is_asset_path( '/trailing.' ) );
	}

	/**
	 * @dataProvider bad_limits
	 * @param mixed $value A ``limits`` value that is not a positive integer.
	 */
	public function test_a_bad_limit_keeps_its_compiled_value( $value ): void {
		$inputs = $this->synced(
			array(),
			array(
				'eventsPerBatch' => $value,
				'bufferEvents'   => 10,
			)
		);

		$this->assertSame( 1000, $inputs->limit( 'eventsPerBatch' ) );
		$this->assertSame( 10, $inputs->limit( 'bufferEvents' ) );
	}

	/**
	 * @return array<string, array{0:mixed}>
	 */
	public static function bad_limits(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -5 ),
			'float'    => array( 500.0 ),
			'string'   => array( '500' ),
			'boolean'  => array( true ),
			'null'     => array( null ),
		);
	}

	public function test_unknown_limits_are_ignored(): void {
		$this->assertSame( array( 'bodyBytes' => 1 ), ProducerInputs::parse_limits( array( 'bodyBytes' => 1, 'newCap' => 9 ) ) );
		$this->assertSame( array(), ProducerInputs::parse_limits( 'not an object' ) );
	}

	public function test_a_member_is_used_only_while_fetched_less_than_14_days_ago(): void {
		$record = array(
			'version'    => 'v1',
			'capture'    => array( 'aiBrowserPattern' => 'newbrowser' ),
			'limits'     => array( 'bufferEvents' => 10 ),
		);
		$now    = time();

		$fresh = ProducerInputs::from_stored( $record + array( 'fetched_at' => $now - ProducerInputsStore::STALE_AFTER_SECONDS + 1 ), $now );
		$stale = ProducerInputs::from_stored( $record + array( 'fetched_at' => $now - ProducerInputsStore::STALE_AFTER_SECONDS ), $now );

		$this->assertSame( 10, $fresh->limit( 'bufferEvents' ) );
		$this->assertTrue( $fresh->matches_ai_browser( 'NewBrowser' ) );
		$this->assertSame( ProducerInputs::compiled(), $stale );
		$this->assertSame( ProducerInputs::compiled(), ProducerInputs::from_stored( $record, $now ), 'No fetch time.' );
		$this->assertSame( ProducerInputs::compiled(), ProducerInputs::from_stored( 'garbage', $now ) );
	}

	/**
	 * @dataProvider versionless_records
	 * @param array<string, mixed> $record A record the sync did not write.
	 */
	public function test_a_record_without_its_version_is_unusable( array $record ): void {
		$record += array(
			'fetched_at' => time(),
			'capture'    => array( 'siteBotPattern' => 'newagent' ),
			'limits'     => array( 'bufferEvents' => 10 ),
		);

		$this->assertSame( ProducerInputs::compiled(), ProducerInputs::from_stored( $record, time() ) );
	}

	/**
	 * @return array<string, array{0:array<string, mixed>}>
	 */
	public static function versionless_records(): array {
		return array(
			'missing'   => array( array() ),
			'empty'     => array( array( 'version' => '' ) ),
			'not text'  => array( array( 'version' => 42 ) ),
			'an array'  => array( array( 'version' => array( 'v1' ) ) ),
		);
	}

	public function test_a_fetch_time_in_the_future_is_unusable(): void {
		$record = array(
			'version' => 'v1',
			'capture' => array(),
			'limits'  => array( 'bufferEvents' => 10 ),
		);
		$now    = time();

		$skewed = ProducerInputs::from_stored( $record + array( 'fetched_at' => $now + ProducerInputs::CLOCK_SKEW_SECONDS ), $now );
		$future = ProducerInputs::from_stored( $record + array( 'fetched_at' => $now + ProducerInputs::CLOCK_SKEW_SECONDS + 1 ), $now );

		$this->assertSame( 10, $skewed->limit( 'bufferEvents' ) );
		$this->assertSame( ProducerInputs::compiled(), $future );
	}

	public function test_each_capture_part_is_validated_on_its_own(): void {
		$inputs = $this->synced(
			array(
				'siteBotPattern'  => 'newagent',
				'assetExtensions' => 'not a list',
			)
		);

		$this->assertTrue( $inputs->matches_site_bot( 'NewAgent' ) );
		$this->assertSame( ProducerInputs::ASSET_EXTENSIONS, $inputs->asset_extensions() );
	}

	public function test_the_stored_record_is_read_once_and_lazily(): void {
		$reads = 0;
		ProducerInputs::load_with(
			function () use ( &$reads ) {
				++$reads;
				return array(
					'version'    => 'v1',
					'fetched_at' => time(),
					'capture'    => array(),
					'limits'     => array( 'bufferEvents' => 10 ),
				);
			}
		);
		$this->assertSame( 0, $reads );

		$this->assertSame( 10, ProducerInputs::current()->limit( 'bufferEvents' ) );
		$this->assertSame( 10, ProducerInputs::current()->limit( 'bufferEvents' ) );
		$this->assertSame( 1, $reads );
	}

	public function test_the_store_revalidates_what_it_keeps_and_autoloads_it(): void {
		$autoload = null;
		\Brain\Monkey\Functions\when( 'update_option' )->alias(
			function ( $name, $value, $flag = null ) use ( &$autoload ) {
				$this->store[ $name ] = $value;
				$autoload             = $flag;
				return true;
			}
		);

		( new ProducerInputsStore() )->replace(
			'v1',
			array(
				'siteBotPattern' => '.*',
				'unknown'        => 'x',
			),
			array(
				'bodyBytes' => 'big',
				'fieldChars' => 256,
			),
			time()
		);

		$this->assertTrue( $autoload );
		$this->assertSame( array(), $this->store[ ProducerInputsStore::OPTION ]['capture'] );
		$this->assertSame( array( 'fieldChars' => 256 ), $this->store[ ProducerInputsStore::OPTION ]['limits'] );
	}

	public function test_a_hand_edited_record_is_validated_on_read(): void {
		// ``wp option update`` bypasses the sync's validation.
		$this->store[ ProducerInputsStore::OPTION ] = array(
			'version'    => 'v1',
			'fetched_at' => time(),
			'capture'    => array( 'siteBotPattern' => '(?:x)' ),
			'limits'     => array( 'bufferEvents' => -1 ),
		);
		ProducerInputs::load_with( fn() => get_option( ProducerInputsStore::OPTION, array() ) );

		$this->assertSame( '/' . ProducerInputs::SITE_BOT_PATTERN . '/i', ProducerInputs::current()->patterns()['siteBotPattern'] );
		$this->assertSame( 5000, ProducerInputs::current()->limit( 'bufferEvents' ) );
	}

	public function test_site_capture_runs_on_the_synced_capture(): void {
		$this->sync(
			array(
				'siteBotPattern'  => 'newagent',
				'assetExtensions' => array( 'heic' ),
				'skippedPrefixes' => array( '/private' ),
			)
		);

		$this->assertTrue( SiteCapture::is_bot_ua( 'Mozilla/5.0 NewAgent/1.0' ) );
		$this->assertFalse( SiteCapture::is_bot_ua( 'Mozilla/5.0 (compatible; GPTBot/1.2)' ) );
		$this->assertTrue( SiteCapture::is_excluded_path( '/photo.heic' ) );
		$this->assertFalse( SiteCapture::is_excluded_path( '/style.css' ) );
		$this->assertTrue( SiteCapture::is_excluded_path( '/private/area' ) );
		$this->assertTrue( SiteCapture::is_excluded_path( '/wp-admin/edit.php' ), 'Framework internals stay compiled.' );
		$this->assertTrue( SiteCapture::is_excluded_path( PageViewCounter::PATH ) );
	}

	public function test_the_page_view_bucket_runs_on_the_synced_capture(): void {
		$this->sync(
			array(
				'pageViewBotPattern' => 'newcrawler',
				'aiBrowserPattern'   => 'newbrowser',
			)
		);

		$this->assertNull( PageViewCounter::bucket( 'Mozilla/5.0 NewCrawler/1.0' ) );
		$this->assertSame( PageViewCounter::BUCKET_AI_BROWSER, PageViewCounter::bucket( 'Mozilla/5.0 NewBrowser/1.0' ) );
		$this->assertSame( PageViewCounter::BUCKET_BROWSER, PageViewCounter::bucket( 'Mozilla/5.0 Comet/1.0' ) );
	}

	public function test_the_field_clip_tightens_but_never_widens_past_the_columns(): void {
		$this->sync_limits( array( 'fieldChars' => 100 ) );
		$this->assertSame( 100, strlen( $this->event_with_ua( str_repeat( 'u', 2000 ) )->ua() ) );

		$this->sync_limits( array( 'fieldChars' => 4096 ) );
		$this->assertSame( Event::MAX_FIELD_CHARS, strlen( $this->event_with_ua( str_repeat( 'u', 2000 ) )->ua() ) );
	}

	public function test_the_signature_clip_is_the_synced_limit(): void {
		$this->sync_limits( array( 'signatureChars' => 10 ) );

		$signature = RequestSignature::from_server(
			array(
				'HTTP_HOST'            => 'acme.example',
				'HTTP_SIGNATURE_AGENT' => str_repeat( 'a', 50 ),
				'HTTP_SIGNATURE_INPUT' => 'i',
				'HTTP_SIGNATURE'       => 'v',
			)
		);

		$this->assertSame( 10, strlen( (string) ( $signature['agent'] ?? '' ) ) );
	}

	public function test_the_wire_cap_is_the_synced_limit(): void {
		$this->sync_limits(
			array(
				'bodyBytes'           => 9000,
				'compressedBodyBytes' => 3000,
			)
		);

		$this->assertSame( function_exists( 'gzencode' ) ? 3000 : 9000, ( new IngestClient() )->wire_cap() );
	}

	public function test_the_flush_interval_is_synced_but_never_under_five_minutes(): void {
		$this->assertSame( 900, FlushScheduler::interval() );

		$this->sync_limits( array( 'flushIntervalSeconds' => 1800 ) );
		$this->assertSame( 1800, FlushScheduler::interval() );

		$this->sync_limits( array( 'flushIntervalSeconds' => 1 ) );
		$this->assertSame( FlushScheduler::MIN_INTERVAL_SECONDS, FlushScheduler::interval() );
	}

	/**
	 * Run on these limits, freshly synced.
	 *
	 * @param array<string, mixed> $limits Raw ``limits``.
	 */
	private function sync_limits( array $limits ): void {
		ProducerInputs::activate( $this->synced( array(), $limits ) );
	}

	/**
	 * An artefact event carrying this User-Agent.
	 *
	 * @param string $ua User-Agent.
	 */
	private function event_with_ua( string $ua ): Event {
		return new Event( 'uuid', '2026-08-10T09:14:22Z', '/llms.txt', $ua, '160.79.104.10', '', 200, 4211 );
	}

	/**
	 * Inputs built from a freshly synced record.
	 *
	 * @param array<string, mixed> $capture Raw ``capture``.
	 * @param array<string, mixed> $limits  Raw ``limits``.
	 */
	private function synced( array $capture, array $limits = array() ): ProducerInputs {
		return ProducerInputs::from_stored(
			array(
				'version'    => 'v1',
				'fetched_at' => time(),
				'capture'    => $capture,
				'limits'     => $limits,
			),
			time()
		);
	}

	/**
	 * Store a capture member as the ranges sync would.
	 *
	 * @param array<string, mixed> $capture Raw ``capture``.
	 */
	private function sync( array $capture ): void {
		( new ProducerInputsStore() )->replace( 'v1', $capture, null, time() );
	}
}
