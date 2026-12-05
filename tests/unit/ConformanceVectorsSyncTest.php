<?php
/**
 * @package Globetrotters\AiPresence\Tests
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Tests\Unit;

use Globetrotters\AiPresence\Tests\Support\ConformanceVectors;
use Globetrotters\AiPresence\Tests\TestCase;

/**
 * Fails when ``tests/fixtures/apex-conformance-vectors.json`` is no longer the
 * backend's file, when a gt-backend checkout sits beside this repo.
 *
 * Looks the backend up as ``bin/sync-conformance-vectors.sh`` does:
 * ``$GT_BACKEND_DIR``, else the nearest sibling ``gt-backend`` walking up from
 * this repo. Skipped when there is none (CI) and when its HEAD lacks
 * ``origin/main``: an unpulled checkout is not a drift.
 *
 * @coversNothing
 */
final class ConformanceVectorsSyncTest extends TestCase {

	private const BACKEND_VECTORS = 'docs/contracts/apex-conformance-vectors.json';

	public function test_the_vendored_vectors_are_the_backends_file(): void {
		$backend = self::find_backend();
		if ( null === $backend ) {
			$this->markTestSkipped( 'no gt-backend checkout' );
		}

		exec(
			'git -C ' . escapeshellarg( $backend ) . ' merge-base --is-ancestor origin/main HEAD 2>/dev/null',
			$output,
			$code
		);
		if ( 0 !== $code ) {
			$this->markTestSkipped( "{$backend} does not contain origin/main" );
		}

		$this->assertSame(
			(string) file_get_contents( $backend . '/' . self::BACKEND_VECTORS ),
			(string) file_get_contents( ConformanceVectors::PATH ),
			"tests/fixtures/apex-conformance-vectors.json differs from {$backend}: run make sync-vectors (or pull gt-backend)"
		);
	}

	/**
	 * The backend checkout to compare against, or null.
	 */
	private static function find_backend(): ?string {
		$env = getenv( 'GT_BACKEND_DIR' );
		if ( is_string( $env ) && '' !== $env ) {
			return is_file( $env . '/' . self::BACKEND_VECTORS ) ? $env : null;
		}
		for ( $dir = dirname( __DIR__, 2 ); dirname( $dir ) !== $dir; $dir = dirname( $dir ) ) {
			$candidate = dirname( $dir ) . '/gt-backend';
			if ( is_file( $candidate . '/' . self::BACKEND_VECTORS ) ) {
				return $candidate;
			}
		}
		return null;
	}
}
