<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Tests\Support\TestCase;

class CoverageGateTest extends TestCase {
	/** @dataProvider cloverReports */
	public function testCoverageGateUsesExactGlobalLineCountsAndRejectsInvalidReports(string $contents, int $expected): void {
		$path = tempnam(sys_get_temp_dir(), 'robokassa-coverage-gate-');
		file_put_contents($path, $contents);
		try {
			$process = proc_open(array(ROBOKASSA_TEST_PHP_BINARY, dirname(__DIR__, 2) . '/scripts/check-coverage.php', $path, '85'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
			$this->assertIsResource($process);
			$output = stream_get_contents($pipes[1]);
			$error = stream_get_contents($pipes[2]);
			fclose($pipes[1]); fclose($pipes[2]);
			$this->assertSame($expected, proc_close($process), $output . $error);
			if ($expected < 2) {
				$this->assertStringContainsString('PHP line coverage:', $output);
				$this->assertSame('', $error);
			} else {
				$this->assertNotSame('', $error);
			}
		} finally { unlink($path); }
	}

	public static function cloverReports(): array {
		$template = '<coverage><project><metrics statements="%s" coveredstatements="%s"/></project></coverage>';
		return array(
			'exact threshold' => array(sprintf($template, 100, 85), 0),
			'above threshold' => array(sprintf($template, 7000, 6001), 0),
			'below threshold' => array(sprintf($template, 100, 84), 1),
			'rounding cannot pass' => array(sprintf($template, 1000000, 849999), 1),
			'empty code' => array(sprintf($template, 0, 0), 2),
			'inconsistent report' => array(sprintf($template, 100, 101), 2),
			'invalid XML' => array('<coverage>invalid', 2),
			'missing metrics' => array('<coverage><project/></coverage>', 2),
		);
	}
}
