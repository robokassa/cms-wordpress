<?php

$root = dirname(__DIR__);
$php = getenv('ROBOKASSA_TEST_PHP_BINARY') ?: PHP_BINARY;
$phpdbg = getenv('ROBOKASSA_TEST_PHPDBG_BINARY') ?: PHP_BINDIR . '/phpdbg';
if (!is_executable($phpdbg)) {
	fwrite(STDERR, "phpdbg не найден; задайте ROBOKASSA_TEST_PHPDBG_BINARY\n");
	exit(1);
}
putenv('ROBOKASSA_TEST_PHP_BINARY=' . $php);
// отключаем gc только в процессе phpdbg: повторный разбор html в dom вызывает сбой движка phpdbg 8.4
$command = array_merge(array($phpdbg, '-d', 'zend.enable_gc=0', '-qrr', $root . '/vendor/bin/phpunit', '--do-not-cache-result', '--coverage-text'), array_slice($argv, 1));
$process = proc_open($command, array(0 => STDIN, 1 => STDOUT, 2 => STDERR), $pipes, $root);
exit(is_resource($process) ? proc_close($process) : 1);
