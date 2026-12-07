<?php

if (!function_exists('current_user_can')) {
	function current_user_can($capability, ...$args) {
		$GLOBALS['robokassa_test_capability_checks'][] = array('capability' => $capability, 'args' => $args);
		$permissions = $GLOBALS['robokassa_test_current_user_can'] ?? true;
		return is_array($permissions) ? !empty($permissions[$capability]) : (bool)$permissions;
	}
}

if (!function_exists('selected')) {
	function selected($selected, $current = true, $display = true) {
		$result = (string)$selected === (string)$current ? ' selected="selected"' : '';
		if ($display) { echo $result; }
		return $result;
	}
}

if (!function_exists('checked')) {
	function checked($checked, $current = true, $display = true) {
		$result = (string)$checked === (string)$current ? ' checked="checked"' : '';
		if ($display) { echo $result; }
		return $result;
	}
}

if (!function_exists('settings_fields')) {
	function settings_fields($group) {
		$GLOBALS['robokassa_test_settings_fields'][] = $group;
		echo '<input type="hidden" name="option_page" value="' . esc_attr($group) . '">';
		echo '<input type="hidden" name="action" value="update">';
		echo '<input type="hidden" name="_wpnonce" value="fixture-' . esc_attr($group) . '-options">';
	}
}

if (!function_exists('esc_textarea')) {
	function esc_textarea($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('esc_attr_e')) {
	function esc_attr_e($value, $domain = null) { echo esc_attr($value); }
}

if (!function_exists('esc_html_e')) {
	function esc_html_e($value, $domain = null) { echo esc_html($value); }
}

if (!function_exists('get_pages')) {
	function get_pages($args = array()) { return $GLOBALS['robokassa_test_pages'] ?? array(); }
}

if (!function_exists('wc_get_order_statuses')) {
	function wc_get_order_statuses() {
		return $GLOBALS['robokassa_test_order_statuses'] ?? array('wc-pending' => 'Ожидает оплаты', 'wc-processing' => 'Обработка', 'wc-completed' => 'Выполнен');
	}
}

if (!function_exists('wc_prices_include_tax')) {
	function wc_prices_include_tax() { return get_option('woocommerce_prices_include_tax') === 'yes'; }
}

if (!function_exists('wc_tax_enabled')) {
	function wc_tax_enabled() { return get_option('woocommerce_calc_taxes') === 'yes'; }
}

if (!class_exists('WC_Tax')) {
	class WC_Tax {
		public static function get_tax_class_slugs() { return array_keys($GLOBALS['robokassa_test_wc_tax_rates'] ?? array()); }
		public static function get_rates($class = '') {
			$GLOBALS['robokassa_test_tax_class_lookups'][] = $class;
			return $GLOBALS['robokassa_test_wc_tax_rates'][$class] ?? array();
		}
	}
}

if (!function_exists('wp_enqueue_script')) {
	function wp_enqueue_script($handle, $src = '', $deps = array(), $version = false, $inFooter = false) {
		$GLOBALS['robokassa_test_enqueued_scripts'][$handle] = compact('src', 'deps', 'version', 'inFooter');
	}
}

if (!function_exists('wp_enqueue_style')) {
	function wp_enqueue_style($handle, $src = '', $deps = array(), $version = false, $media = 'all') {
		$GLOBALS['robokassa_test_enqueued_styles'][$handle] = compact('src', 'deps', 'version', 'media');
	}
}

if (!function_exists('add_submenu_page')) {
	function add_submenu_page($parent, $pageTitle, $menuTitle, $capability, $slug, $callback = '') {
		$GLOBALS['robokassa_test_submenus'][$slug] = compact('parent', 'pageTitle', 'menuTitle', 'capability', 'callback');
		return $parent . '_page_' . $slug;
	}
}
