<?php

$path = $argv[1] ?? dirname(__DIR__) . '/test-results/coverage.xml';
$minimum = $argv[2] ?? '85';
if (!is_numeric($minimum) || !is_finite((float)$minimum) || (float)$minimum < 0 || (float)$minimum > 100 || !is_readable($path)) {
	fwrite(STDERR, "укажите доступный отчёт Clover и порог покрытия от 0 до 100\n");
	exit(2);
}
$contents = file_get_contents($path);
$previous = libxml_use_internal_errors(true);
try {
	$report = stripos($contents, '<!DOCTYPE') === false ? simplexml_load_string($contents, 'SimpleXMLElement', LIBXML_NONET) : false;
} finally {
	libxml_clear_errors();
	libxml_use_internal_errors($previous);
}
$metrics = $report !== false ? $report->project->metrics : null;
$statements = $metrics !== null ? (string)$metrics['statements'] : '';
$covered = $metrics !== null ? (string)$metrics['coveredstatements'] : '';
if (!ctype_digit($statements) || !ctype_digit($covered) || (int)$statements <= 0 || (int)$covered > (int)$statements) {
	fwrite(STDERR, "отчёт Clover не содержит корректных общих показателей покрытия строк\n");
	exit(2);
}
$percentage = 100 * (int)$covered / (int)$statements;
printf("PHP line coverage: %.2f%% (%d/%d), minimum %.2f%%\n", $percentage, (int)$covered, (int)$statements, (float)$minimum);
exit($percentage >= (float)$minimum ? 0 : 1);
