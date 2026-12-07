<?php

if (!function_exists('as_get_scheduled_actions')) {
	function as_get_scheduled_actions($query, $returnFormat = 'OBJECT') {
		$GLOBALS['robokassa_test_as_queries'][] = $query;
		$actions = $GLOBALS['robokassa_test_as_actions'][$query['hook']] ?? array();
		return array_slice($actions, $query['offset'] ?? 0, $query['per_page'] ?? 100);
	}
}

if (!function_exists('as_next_scheduled_action')) {
	function as_next_scheduled_action($hook, $args = array(), $group = '') {
		foreach ($GLOBALS['robokassa_test_scheduled_events'] ?? array() as $event) {
			if ($event['hook'] === $hook && $event['args'] === $args && ($event['group'] ?? '') === $group) {
				return $event['timestamp'];
			}
		}
		return false;
	}
}

if (!function_exists('as_unschedule_all_actions')) {
	function as_unschedule_all_actions($hook, $args = array(), $group = '') {
		$GLOBALS['robokassa_test_as_unscheduled'][] = compact('hook', 'args', 'group');
	}
}
