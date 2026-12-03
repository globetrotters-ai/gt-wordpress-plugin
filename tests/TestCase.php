<?php
/**
 * Base test case wiring Brain\Monkey.
 *
 * @package Globetrotters\AiPresence\Tests
 */

declare(strict_types=1);

namespace Globetrotters\AiPresence\Tests;

use Brain\Monkey;
use Globetrotters\AiPresence\Analytics\ProducerInputs;
use Globetrotters\AiPresence\Serving\ServedSet;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Sets up and tears down Brain\Monkey for each test.
 */
abstract class TestCase extends PHPUnitTestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		// The served set is per request in production; per test here.
		ServedSet::activate( null );
		ProducerInputs::activate( null );
		Monkey\tearDown();
		parent::tearDown();
	}
}
