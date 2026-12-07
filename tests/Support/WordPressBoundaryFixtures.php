<?php

require_once __DIR__ . '/AdminFormFixtures.php';

class Robokassa_Test_Json_Response extends RuntimeException {
	public $success;
	public $data;
	public $status;

	public function __construct($success, $data, $status = null) {
		parent::__construct('перехвачен ответ WordPress JSON');
		$this->success = $success;
		$this->data = $data;
		$this->status = $status ?? 200;
	}
}

class Robokassa_Test_Wp_Die extends RuntimeException {
	public $status;

	public function __construct($message, $status = 500) {
		parent::__construct(is_scalar($message) ? (string)$message : 'WordPress завершил запрос');
		$this->status = $status;
	}
}

function wp_send_json_success($data = null, $status = null, $flags = 0) {
	throw new Robokassa_Test_Json_Response(true, $data, $status);
}

function wp_send_json_error($data = null, $status = null, $flags = 0) {
	throw new Robokassa_Test_Json_Response(false, $data, $status);
}

function wp_die($message = '', $title = '', $args = array()) {
	throw new Robokassa_Test_Wp_Die($message, is_array($args) ? ($args['response'] ?? 500) : (is_int($args) ? $args : 500));
}

function wp_create_nonce($action = -1) {
	return 'fixture-nonce-' . hash('sha256', (string)$action);
}

function check_ajax_referer($action = -1, $queryArg = false, $stop = true) {
	$GLOBALS['robokassa_test_nonce_checks'][] = array($action, $queryArg);
	$value = $_REQUEST[$queryArg ?: '_ajax_nonce'] ?? $_POST[$queryArg ?: '_ajax_nonce'] ?? $_REQUEST['_wpnonce'] ?? '';
	$valid = $GLOBALS['robokassa_test_nonce_valid'] ?? (is_string($value) && hash_equals(wp_create_nonce($action), $value));
	if (!$valid && $stop) {
		wp_die('-1', '', array('response' => 403));
	}
	return $valid ? 1 : false;
}

function get_post_meta($id, $key = '', $single = false) {
	$meta = $GLOBALS['robokassa_test_post_meta'][$id] ?? array();
	if ($key === '') {
		return $meta;
	}
	$value = $meta[$key] ?? '';
	return $single ? $value : ($value === '' ? array() : array($value));
}

function woocommerce_wp_select($field) {
	$GLOBALS['robokassa_test_select_fields'][] = $field;
	echo '<select id="' . esc_attr($field['id']) . '">';
	foreach ($field['options'] as $value => $label) {
		echo '<option value="' . esc_attr($value) . '"' . selected($field['value'] ?? '', $value, false) . '>' . esc_html($label) . '</option>';
	}
	echo '</select>';
}

function woocommerce_wp_text_input($field) {
	$GLOBALS['robokassa_test_text_fields'][] = $field;
	echo '<input id="' . esc_attr($field['id']) . '" value="' . esc_attr($field['value'] ?? '') . '" />';
}

function get_current_screen() {
	return $GLOBALS['robokassa_test_screen'] ?? null;
}

function wp_register_script($handle, $src, $deps = array(), $version = false, $inFooter = false) {
	$GLOBALS['robokassa_test_registered_scripts'][$handle] = compact('src', 'deps', 'version', 'inFooter');
	return true;
}

function wp_script_is($handle, $status = 'enqueued') {
	return isset($GLOBALS[$status === 'registered' ? 'robokassa_test_registered_scripts' : 'robokassa_test_enqueued_scripts'][$handle]);
}

function wp_localize_script($handle, $objectName, $data) {
	$GLOBALS['robokassa_test_localized_scripts'][$handle][$objectName] = $data;
	return true;
}

function is_checkout() { return !empty($GLOBALS['robokassa_test_page_flags']['is_checkout']); }
function is_checkout_pay_page() { return !empty($GLOBALS['robokassa_test_page_flags']['is_checkout_pay_page']); }
function is_order_received_page() { return !empty($GLOBALS['robokassa_test_page_flags']['is_order_received_page']); }
function is_product() { return !empty($GLOBALS['robokassa_test_page_flags']['is_product']); }
function is_shop() { return !empty($GLOBALS['robokassa_test_page_flags']['is_shop']); }
function is_product_taxonomy() { return !empty($GLOBALS['robokassa_test_page_flags']['is_product_taxonomy']); }

function wc_get_price_to_display($product, $args = array()) {
	return $GLOBALS['robokassa_test_display_prices'][$product->get_id()] ?? $product->get_price();
}

function sanitize_html_class($value) {
	return preg_replace('/[^A-Za-z0-9_-]/', '', (string)$value);
}

function esc_js($value) {
	return str_replace(array("\r", "\n", "'", '"', '<', '>'), array('', '\\n', "\\'", '&quot;', '&lt;', '&gt;'), (string)$value);
}

function get_file_data($file, $headers, $context = '') {
	$data = file_get_contents($file);
	$result = array();
	foreach ($headers as $key => $label) {
		preg_match('/^[ \t\/*#@]*' . preg_quote($label, '/') . ':(.*)$/mi', $data, $matches);
		$result[$key] = isset($matches[1]) ? trim($matches[1]) : '';
	}
	return $result;
}
