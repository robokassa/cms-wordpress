<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Tests\Support\TestCase;

class PluginLayoutTest extends TestCase {
	public function testPluginEntryFileKeepsItsInstalledName(): void {
		$root = dirname(__DIR__, 2);
		$this->assertSame($root . '/wp_robokassa.php', ROBOKASSA_PLUGIN_FILE);
		$this->assertSame(array($root . '/wp_robokassa.php'), glob($root . '/*.php'));
	}

	/** @dataProvider internalFiles */
	public function testInternalFilesCannotRunOutsideWordPress(string $file): void {
		$process = proc_open(array(ROBOKASSA_TEST_PHP_BINARY, '-r', 'require ' . var_export($file, true) . '; echo "unexpected execution";'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		$this->assertIsResource($process);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$this->assertSame(0, proc_close($process), $output . $error);
		$this->assertSame('', $output);
		$this->assertSame('', $error);
	}

	public static function internalFiles(): array {
		$root = dirname(__DIR__, 2);
		$files = array($root . '/wp_robokassa.php');
		foreach (array('includes', 'templates') as $directory) {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
			foreach ($iterator as $file) {
				if ($file->getExtension() === 'php') {
					$files[] = $file->getPathname();
				}
			}
		}
		sort($files);
		$result = array();
		foreach ($files as $file) {
			$result[substr($file, strlen($root) + 1)] = array($file);
		}
		return $result;
	}
}
