<?php

$root = dirname(__DIR__);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$failed = false;
$count = 0;
foreach ($iterator as $file) {
	$path = $file->getPathname();
	$relative = substr($path, strlen($root) + 1);
	if ($file->getExtension() !== 'php' || preg_match('#^(?:vendor|node_modules|\.git|\.wp-env-home|\.cache|artifacts)/#', $relative)) {
		continue;
	}
	$process = proc_open(array(PHP_BINARY, '-d', 'short_open_tag=0', '-l', $path), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($process)) {
		exit(1);
	}
	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	if (proc_close($process) !== 0) {
		fwrite(STDERR, $output);
		$failed = true;
	}
	$count++;
}
echo 'PHP syntax: ' . $count . ' files' . "\n";
exit($failed ? 1 : 0);
