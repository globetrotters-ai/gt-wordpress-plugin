<?php
/**
 * The synced ``capture`` and ``limits`` members of the ranges document.
 *
 * @package Globetrotters\AiPresence
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Analytics;

/**
 * Keeps the ``capture`` and ``limits`` members of the
 * ``GET <ingest endpoint>/ranges`` document (ingest contract § "Producer inputs
 * (v8)") for {@see ProducerInputs} to read.
 *
 * One option, ``gtaip_producer_inputs``: ``{version, fetched_at, capture,
 * limits}``, where ``version`` is the ranges document's and each member is what
 * {@see ProducerInputs::parse_capture()} / {@see ProducerInputs::parse_limits()}
 * kept. Autoloaded, unlike the other synced lists: the site capture gate reads
 * the bot pattern on every front-end request, and the record is about 1 KB.
 *
 * The ranges sync is the only writer: a ``200`` replaces it, a ``304``
 * re-stamps ``fetched_at``, a failure leaves it alone. This class knows nothing
 * about the ranges.
 */
final class ProducerInputsStore {

	public const OPTION = 'gtaip_producer_inputs';

	/**
	 * A record fetched this long ago or more is no longer used; the same window
	 * as the other synced lists.
	 */
	public const STALE_AFTER_SECONDS = 14 * DAY_IN_SECONDS;

	/**
	 * The stored record's version, or null when there is none.
	 */
	public function version(): ?string {
		$stored = $this->stored();
		return array() === $stored ? null : $stored['version'];
	}

	/**
	 * Replace the record with a freshly fetched one, and run on it for the rest
	 * of this request.
	 *
	 * @param string $version The ranges document's version.
	 * @param mixed  $capture Decoded ``capture`` member (null when absent).
	 * @param mixed  $limits  Decoded ``limits`` member (null when absent).
	 * @param int    $now     Unix time.
	 */
	public function replace( string $version, $capture, $limits, int $now ): void {
		$this->write(
			array(
				'version'    => $version,
				'fetched_at' => $now,
				'capture'    => ProducerInputs::parse_capture( $capture ),
				'limits'     => ProducerInputs::parse_limits( $limits ),
			),
			$now
		);
	}

	/**
	 * Mark the stored record current again, after a ``304`` on the ranges
	 * document. Nothing to stamp when there is no record.
	 *
	 * @param int $now Unix time.
	 */
	public function restamp( int $now ): void {
		$stored = $this->stored();
		if ( array() === $stored ) {
			return;
		}
		$stored['fetched_at'] = $now;
		$this->write( $stored, $now );
	}

	/**
	 * The stored record. Empty array when there is none or it is unreadable.
	 *
	 * @return array{version:string, fetched_at:mixed, capture:mixed, limits:mixed}|array{}
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_string( $stored['version'] ) ) {
			return array();
		}
		return array(
			'version'    => $stored['version'],
			'fetched_at' => $stored['fetched_at'] ?? 0,
			'capture'    => $stored['capture'] ?? null,
			'limits'     => $stored['limits'] ?? null,
		);
	}

	/**
	 * The one writer of the option.
	 *
	 * @param array<string, mixed> $value Option value.
	 * @param int                  $now   Unix time.
	 */
	private function write( array $value, int $now ): void {
		update_option( self::OPTION, $value, true );
		ProducerInputs::activate( ProducerInputs::from_stored( $value, $now ) );
	}
}
