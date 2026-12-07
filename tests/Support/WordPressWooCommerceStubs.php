<?php

if (!defined('ABSPATH')) {
	define('ABSPATH', dirname(__DIR__, 2) . '/');
}

if (!defined('MINUTE_IN_SECONDS')) {
	define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
	define('HOUR_IN_SECONDS', 3600);
}

class WC_Log_Handler_DB {
}

class WC_Logger {
	private $handlers;

	public function __construct($handlers = null) {
		$this->handlers = $handlers;
	}

	public function debug($message, $context = array()) {
		if (!empty($GLOBALS['robokassa_test_logger_throw'])) {
			throw new \RuntimeException('logger unavailable');
		}
		$GLOBALS['robokassa_test_log_entries'][] = array(
			'handlers' => $this->handlers,
			'message' => $message,
			'context' => $context,
		);
	}
}

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct($code = '', $message = '', $data = null) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

class WP_Post {
	public $ID;

	public function __construct($id = 0) {
		$this->ID = $id;
	}
}

class WC_Product {
	private $meta = array();
	private $title;
	private $type;
	private $parentId;

	public function __construct($title = 'Product', array $meta = array(), $type = 'simple', $parentId = 0) {
		$this->title = $title;
		$this->meta = $meta;
		$this->type = $type;
		$this->parentId = $parentId;
	}

	public function is_type($type) {
		return $this->type === $type;
	}

	public function get_parent_id() {
		return $this->parentId;
	}

	public function get_meta($key, $single = true) {
		return isset($this->meta[$key]) ? $this->meta[$key] : '';
	}

	public function update_meta_data($key, $value) {
		$this->meta[$key] = $value;
	}

	public function delete_meta_data($key) {
		unset($this->meta[$key]);
	}

	public function get_title() {
		return $this->title;
	}
}

function wc_get_product($productId) {
	return isset($GLOBALS['robokassa_test_products'][$productId]) ? $GLOBALS['robokassa_test_products'][$productId] : false;
}

function woocommerce_wp_checkbox($field) {
	$GLOBALS['robokassa_test_checkbox_fields'][] = $field;
	echo '<p class="form-field"><input type="checkbox" id="' . esc_attr($field['id']) . '" /></p>';
}

class WC_Order_Item {
}

class WC_Order_Item_Product extends WC_Order_Item {
	private $product;
	private $quantity;
	private $total;
	private $meta;
	private $id;
	private $name;
	private $order;

	public function __construct($product = null, $quantity = 1, $total = 0, array $meta = array(), $id = 1, $name = '') {
		$this->product = $product;
		$this->quantity = $quantity;
		$this->total = $total;
		$this->meta = $meta;
		$this->id = $id;
		$this->name = $name !== '' ? $name : ($product ? $product->get_title() : 'Product');
	}

	public function get_product() {
		return $this->product;
	}

	public function get_quantity() {
		return $this->quantity;
	}

	public function get_total() {
		return $this->total;
	}

	public function get_total_tax() {
		return 0;
	}

	public function get_meta($key, $single = true) {
		return isset($this->meta[$key]) ? $this->meta[$key] : '';
	}

	public function update_meta_data($key, $value) {
		$this->meta[$key] = $value;
	}

	public function add_meta_data($key, $value, $unique = false) {
		$this->meta[$key] = $value;
	}

	public function delete_meta_data($key) {
		unset($this->meta[$key]);
	}

	public function save() {
	}

	public function get_id() {
		return $this->id;
	}

	public function get_name() {
		return $this->name;
	}

	public function set_order($order) {
		$this->order = $order;
	}

	public function get_order() {
		return $this->order;
	}

	public function get_order_id() {
		return $this->order ? $this->order->get_id() : 0;
	}
}

class Robokassa_Test_Fee_Item {
	private $name;
	private $quantity;
	private $total;

	public function __construct($name, $quantity, $total) {
		$this->name = $name;
		$this->quantity = $quantity;
		$this->total = $total;
	}

	public function get_name() {
		return $this->name;
	}

	public function get_quantity() {
		return $this->quantity;
	}

	public function get_total() {
		return $this->total;
	}
}

class WC_Order {
	private $data;
	private $changedMeta = array();
	public $billing_address_1 = '';
	public $billing_address_2 = '';
	public $billing_first_name = '';
	public $billing_last_name = '';

	public function __construct($order = 0) {
		if (is_array($order)) {
			$this->data = $order;
			$this->changedMeta = array_fill_keys(array_keys($order['meta'] ?? array()), true);
			$this->attachOrderToItems();
			return;
		}

		$orders = $GLOBALS['robokassa_test_order_cache'] ?? $GLOBALS['robokassa_test_orders'];
		$this->data = isset($orders[$order])
			? $orders[$order]
			: array();

		foreach (array('billing_address_1', 'billing_address_2', 'billing_first_name', 'billing_last_name') as $field) {
			if (isset($this->data[$field])) {
				$this->{$field} = $this->data[$field];
			}
		}

		$this->attachOrderToItems();
	}

	public function get_items($type = 'line_item') {
		$key = array(
			'line_item' => 'items',
			'fee' => 'fees',
			'shipping' => 'shipping_items',
		)[$type] ?? 'items';
		return isset($this->data[$key]) ? $this->data[$key] : array();
	}

	public function get_item($item_id) {
		foreach ($this->get_items() as $item) {
			if (method_exists($item, 'get_id') && (int)$item->get_id() === (int)$item_id) {
				return $item;
			}
		}
		return false;
	}

	public function get_total() {
		return isset($this->data['total']) ? $this->data['total'] : 0;
	}

	public function get_total_refunded() {
		return isset($this->data['total_refunded']) ? $this->data['total_refunded'] : 0;
	}

	public function get_refunds() {
		return isset($GLOBALS['robokassa_test_refunds'][$this->get_id()])
			? $GLOBALS['robokassa_test_refunds'][$this->get_id()]
			: array();
	}

	public function get_shipping_total() {
		return isset($this->data['shipping']) ? $this->data['shipping'] : 0;
	}

	public function get_shipping_tax() {
		return $this->data['shipping_tax'] ?? 0;
	}

	public function get_currency() {
		return $this->data['currency'] ?? 'RUB';
	}

	public function get_billing_email() {
		return $this->data['billing_email'] ?? 'buyer@example.test';
	}

	public function get_transaction_id() {
		return $this->data['transaction_id'] ?? '';
	}

	public function set_transaction_id($transactionId) {
		$this->data['transaction_id'] = $transactionId;
	}

	public function get_cart_tax() {
		return $this->data['cart_tax'] ?? 0;
	}

	public function get_item_count() {
		return array_sum(array_map(static function ($item) { return $item->get_quantity(); }, $this->get_items()));
	}

	public function get_id() {
		return isset($this->data['id']) ? $this->data['id'] : 0;
	}

	public function get_qty_refunded_for_item($item_id) {
		return isset($this->data['refunded'][$item_id]) ? $this->data['refunded'][$item_id] : 0;
	}

	public function add_order_note($note) {
		$data = apply_filters('woocommerce_new_order_note_data', array('comment_content' => $note), array('order_id' => $this->get_id()));
		$GLOBALS['robokassa_test_orders'][$this->get_id()]['notes'][] = $data['comment_content'];
		$GLOBALS['robokassa_test_orders'][$this->get_id()]['note_meta'][] = $data['comment_meta'] ?? array();
		if (isset($GLOBALS['robokassa_test_order_save_callback'])) {
			call_user_func($GLOBALS['robokassa_test_order_save_callback'], $GLOBALS['robokassa_test_orders'][$this->get_id()]);
		}
		if (isset($GLOBALS['robokassa_test_note_callback'])) {
			call_user_func($GLOBALS['robokassa_test_note_callback'], $this, $note);
		}
		return count($GLOBALS['robokassa_test_orders'][$this->get_id()]['notes']);
	}

	public function get_meta($key, $single = true) {
		return isset($this->data['meta'][$key]) ? $this->data['meta'][$key] : '';
	}

	public function update_meta_data($key, $value) {
		$this->data['meta'][$key] = $value;
		$this->changedMeta[$key] = true;
	}

	public function delete_meta_data($key) {
		unset($this->data['meta'][$key]);
		$this->changedMeta[$key] = true;
	}

	private function writeMeta() {
		$meta = $GLOBALS['robokassa_test_orders'][$this->get_id()]['meta'] ?? array();
		foreach ($this->changedMeta as $key => $changed) {
			if (array_key_exists($key, $this->data['meta'] ?? array())) {
				$meta[$key] = $this->data['meta'][$key];
			} else {
				unset($meta[$key]);
			}
		}
		$this->changedMeta = array();
		return $meta;
	}

	public function save() {
		if ($this->get_id() > 0) {
			$stored = $GLOBALS['robokassa_test_orders'][$this->get_id()] ?? array();
			$meta = $this->writeMeta();
			if ($meta || isset($stored['meta']) || isset($this->data['meta'])) { $this->data['meta'] = $meta; }
			foreach (array('notes', 'note_meta') as $key) {
				if (isset($stored[$key])) { $this->data[$key] = $stored[$key]; }
			}
			$GLOBALS['robokassa_test_orders'][$this->get_id()] = $this->data;
			if (isset($GLOBALS['robokassa_test_order_save_callback'])) {
				call_user_func($GLOBALS['robokassa_test_order_save_callback'], $this->data);
			}
		}
		return $this->get_id();
	}

	public function save_meta_data() {
		if (isset($GLOBALS['robokassa_test_meta_save_callback'])) {
			call_user_func($GLOBALS['robokassa_test_meta_save_callback'], $this);
		}
		$GLOBALS['robokassa_test_orders'][$this->get_id()]['meta'] = $this->writeMeta();
		if (isset($GLOBALS['robokassa_test_order_save_callback'])) {
			call_user_func($GLOBALS['robokassa_test_order_save_callback'], $GLOBALS['robokassa_test_orders'][$this->get_id()]);
		}
	}

	public function payment_complete() {
		if (isset($GLOBALS['robokassa_test_payment_complete_callback'])) {
			call_user_func($GLOBALS['robokassa_test_payment_complete_callback'], $this);
		}
		if (!empty($this->data['payment_failure'])) {
			return false;
		}
		$this->data['payment_complete_calls'] = isset($this->data['payment_complete_calls'])
			? $this->data['payment_complete_calls'] + 1
			: 1;
		$this->data['status'] = apply_filters('woocommerce_payment_complete_order_status', 'processing', $this->get_id());
		$this->data['date_paid'] = time();
		$this->save();
		if (isset($GLOBALS['robokassa_test_after_payment_callback'])) {
			return call_user_func($GLOBALS['robokassa_test_after_payment_callback'], $this);
		}
		return true;
	}

	public function update_status($status) {
		if (isset($GLOBALS['robokassa_test_status_callback'])) {
			call_user_func($GLOBALS['robokassa_test_status_callback'], $this, $status);
		}
		$this->data['status'] = $status;
		$this->save();
		return true;
	}

	public function set_status($status) {
		$previous = $this->get_status();
		$this->data['status'] = $status;
		return array('from' => $previous, 'to' => $status);
	}

	public function get_data_store() {
		return new class {
			public function update($order) {
				$order->save();
			}
		};
	}

	public function read_meta_data($force = false) {
		if ($force && isset($GLOBALS['robokassa_test_orders'][$this->get_id()])) {
			$orders = $GLOBALS['robokassa_test_order_cache'] ?? $GLOBALS['robokassa_test_orders'];
			$this->data['meta'] = $orders[$this->get_id()]['meta'] ?? array();
			$this->changedMeta = array();
		}
	}

	public function get_date_paid($context = 'view') {
		return $this->data['date_paid'] ?? null;
	}

	public function set_date_paid($value) {
		$this->data['date_paid'] = $value;
	}

	public function is_paid() {
		return in_array($this->get_status(), array('processing', 'completed'), true);
	}

	public function get_billing_address_1() { return $this->data['billing_address_1'] ?? ''; }
	public function get_billing_address_2() { return $this->data['billing_address_2'] ?? ''; }
	public function get_billing_first_name() { return $this->data['billing_first_name'] ?? ''; }
	public function get_billing_last_name() { return $this->data['billing_last_name'] ?? ''; }

	public function get_billing_phone() {
		return $this->data['billing_phone'] ?? '';
	}

	public function get_status() {
		return isset($this->data['status']) ? $this->data['status'] : 'pending';
	}

	public function get_payment_method() {
		return isset($this->data['payment_method']) ? $this->data['payment_method'] : '';
	}

	public function get_checkout_payment_url($on_checkout = false) {
		return isset($this->data['checkout_payment_url'])
			? $this->data['checkout_payment_url']
			: 'https://shop.example.test/checkout/order-pay';
	}

	public function get_checkout_order_received_url() {
		return isset($this->data['checkout_order_received_url'])
			? $this->data['checkout_order_received_url']
			: 'https://shop.example.test/checkout/order-received/' . $this->get_id() . '/?key=' . $this->get_order_key();
	}

	public function get_view_order_url() {
		return isset($this->data['view_order_url'])
			? $this->data['view_order_url']
			: 'https://shop.example.test/my-account/view-order/' . $this->get_id() . '/';
	}

	public function get_order_key() {
		return isset($this->data['order_key']) ? $this->data['order_key'] : '';
	}

	public function export_data() {
		return $this->data;
	}

	private function attachOrderToItems() {
		foreach (isset($this->data['items']) ? $this->data['items'] : array() as $item) {
			if (method_exists($item, 'set_order')) {
				$item->set_order($this);
			}
		}
	}
}

class WC_Order_Refund extends WC_Order {
	public function get_amount() {
		$data = $this->export_data();
		return isset($data['amount']) ? $data['amount'] : abs((float)$this->get_total());
	}

	public function get_reason() {
		$data = $this->export_data();
		return isset($data['reason']) ? $data['reason'] : '';
	}
}

class WC_Payment_Gateway {
	public $id;
	public $method_title;
	public $method_description;
	public $description;
	public $title;
	public $long_name;
	public $enabled = 'yes';
	public $supports = array();
	public $form_fields = array();
	public $settings = array();

	public function init_settings() {
		$this->settings = get_option('woocommerce_' . $this->id . '_settings', array());
	}

	public function get_option($key, $default = '') {
		return array_key_exists($key, $this->settings) ? $this->settings[$key] : $default;
	}

	public function process_admin_options() {
		return true;
	}

	public function is_available() {
		return $this->enabled === 'yes';
	}

	public function can_refund_order($order) {
		return (bool)$order && in_array('refunds', $this->supports, true);
	}
}

class wpdb {
	public $prefix = 'wp_';
	public $last_error = '';

	public function __call($method, $arguments) {
		if ($method === 'prepare') {
			$sql = array_shift($arguments);
			if (count($arguments) === 1 && is_array($arguments[0])) {
				$arguments = $arguments[0];
			}
			return preg_replace_callback('/%[sdf]/', static function ($match) use (&$arguments) {
				$value = array_shift($arguments);
				if ($match[0] === '%d') {
					return (string)(int)$value;
				}
				if ($match[0] === '%f') {
					return (string)(float)$value;
				}
				return "'" . str_replace("'", "''", (string)$value) . "'";
			}, $sql);
		}
		if ($method === 'get_var') {
			return preg_match('/GET_LOCK|RELEASE_LOCK|IS_USED_LOCK/', $arguments[0]) ? '1' : null;
		}
		if ($method === 'query') {
			return 0;
		}
		throw new BadMethodCallException('неподдерживаемый метод wpdb stub: ' . $method);
	}
}

class WC_Data_Store {
	public static function load($type) {
		return new self();
	}

	public function get_current_class_name() {
		return self::class;
	}

	public function clear_cached_data(array $orderIds) {
		unset($GLOBALS['robokassa_test_order_cache']);
	}
}

function wp_cache_delete($key, $group = '') {
	return true;
}

class Robokassa_Test_Session {
	private $values = array();

	public function get($key) {
		return isset($this->values[$key]) ? $this->values[$key] : null;
	}

	public function set($key, $value) {
		$this->values[$key] = $value;
	}
}

class WC_Cart {
	public $fees = array();
	private $total;

	public function __construct($total = 100) {
		$this->total = $total;
	}

	public function get_cart_contents_total() {
		return $this->total;
	}

	public function add_fee($name, $amount, $taxable = false) {
		$this->fees[] = compact('name', 'amount', 'taxable');
	}
}

class Robokassa_Test_WC_Container {
	public $session;
	public $cart;

	public function __construct() {
		$this->session = new Robokassa_Test_Session();
		$this->cart = null;
	}
}

function get_option($key, $default = false) {
	return array_key_exists($key, $GLOBALS['robokassa_test_options'])
		? $GLOBALS['robokassa_test_options'][$key]
		: $default;
}

function get_query_var($key, $default = '') {
	return $GLOBALS['robokassa_test_query_vars'][$key] ?? $default;
}

function update_option($key, $value, $autoload = null) {
	$GLOBALS['robokassa_test_options'][$key] = apply_filters('sanitize_option_' . $key, $value, $key, $value);
	return true;
}

function add_option($key, $value, $deprecated = '', $autoload = null) {
	if (!array_key_exists($key, $GLOBALS['robokassa_test_options'])) {
		$GLOBALS['robokassa_test_options'][$key] = $value;
		return true;
	}
	return false;
}

function delete_option($key) {
	unset($GLOBALS['robokassa_test_options'][$key]);
	return true;
}

function add_action($hook, $callback, $priority = 10, $acceptedArgs = 1) {
	$GLOBALS['robokassa_test_actions'][$hook][] = array($callback, $acceptedArgs);
}

function do_action($hook, ...$args) {
	$GLOBALS['robokassa_test_action_counts'][$hook] = ($GLOBALS['robokassa_test_action_counts'][$hook] ?? 0) + 1;
	foreach ($GLOBALS['robokassa_test_actions'][$hook] ?? array() as $action) {
		call_user_func_array($action[0], array_slice($args, 0, $action[1]));
	}
}

function add_filter($hook, $callback, $priority = 10, $acceptedArgs = 1) {
	$GLOBALS['robokassa_test_filters'][$hook][$priority][] = array($callback, $acceptedArgs);
}

function did_action($hook) {
	return $GLOBALS['robokassa_test_action_counts'][$hook] ?? 0;
}

function register_setting($group, $name, $args = array()) {
	$GLOBALS['robokassa_test_registered_settings'][$group][$name] = $args;
	if (isset($args['sanitize_callback'])) {
		add_filter('sanitize_option_' . $name, $args['sanitize_callback']);
	}
}

function add_settings_error($setting, $code, $message, $type = 'error') {
	$GLOBALS['robokassa_test_settings_errors'][] = compact('setting', 'code', 'message', 'type');
}

function settings_errors() {
}

function sanitize_textarea_field($value) {
	return trim(strip_tags((string)$value));
}

function esc_url_raw($value, $protocols = array('http', 'https')) {
	$value = trim((string)$value);
	$scheme = parse_url($value, PHP_URL_SCHEME);
	return $scheme !== null && $scheme !== false && !in_array(strtolower($scheme), $protocols, true) ? '' : $value;
}

function wp_kses($value, $allowed = array()) {
	$tags = implode('', array_map(static function ($tag) { return '<' . $tag . '>'; }, array_keys($allowed)));
	$value = strip_tags((string)$value, $tags);
	return preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s>]+)/i', '', $value);
}

function wp_kses_post($value) {
	return wp_kses($value, array_fill_keys(array('a', 'p', 'div', 'span', 'br', 'strong', 'em', 'b', 'i', 'ul', 'li'), array()));
}

function remove_filter($hook, $callback, $priority = 10) {
	foreach ($GLOBALS['robokassa_test_filters'][$hook][$priority] ?? array() as $index => $filter) {
		if ($filter[0] === $callback) {
			unset($GLOBALS['robokassa_test_filters'][$hook][$priority][$index]);
		}
	}
}

function wc_get_order_notes($args) {
	$order = $GLOBALS['robokassa_test_orders'][$args['order_id']] ?? array();
	$notes = array();
	foreach ($order['notes'] ?? array() as $index => $content) {
		if (isset($args['meta_key']) && ($order['note_meta'][$index][$args['meta_key']] ?? '') !== $args['meta_value']) {
			continue;
		}
		if (isset($args['search']) && strpos($content, $args['search']) === false) {
			continue;
		}
		$notes[] = (object) array('content' => $content, 'id' => $index + 1);
	}
	return $notes;
}

function register_activation_hook() {
}

function register_deactivation_hook() {
}

function is_plugin_active($plugin) {
	return $plugin === 'woocommerce/woocommerce.php';
}

function apply_filters($hook, $value, ...$args) {
	$filters = $GLOBALS['robokassa_test_filters'][$hook] ?? array();
	ksort($filters);
	foreach ($filters as $group) {
		foreach ($group as $filter) {
			$value = call_user_func_array($filter[0], array_slice(array_merge(array($value), $args), 0, $filter[1]));
		}
	}
	return $value;
}

function wc_format_decimal($value, $decimals = 2) {
	return number_format((float)$value, (int)$decimals, '.', '');
}

function sanitize_text_field($value) {
	return trim(strip_tags((string)$value));
}

function sanitize_key($value) {
	return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$value));
}

function wp_unslash($value) {
	return is_string($value) ? stripslashes($value) : $value;
}

function wc_clean($value) {
	return sanitize_text_field($value);
}

function esc_attr($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function esc_html($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function esc_url($value) {
	return (string)$value;
}

function esc_html__($value) {
	return $value;
}

function esc_attr__($value) {
	return $value;
}

function __($value) {
	return $value;
}

function get_locale() {
	return 'ru_RU';
}

function wp_json_encode($value, $flags = 0) {
	return json_encode($value, $flags);
}

function is_wp_error($value) {
	return $value instanceof WP_Error;
}

function add_query_arg($key, $value = null, $url = '') {
	$args = is_array($key) ? $key : array($key => $value);
	if (is_array($key)) {
		$url = (string)$value;
	}
	$separator = strpos($url, '?') === false ? '?' : '&';
	return $url . $separator . http_build_query($args);
}

function wp_remote_post($url, $args = array()) {
	$GLOBALS['robokassa_test_http_requests'][] = array('method' => 'POST', 'url' => $url, 'args' => $args);
	if (isset($GLOBALS['robokassa_test_http_callback'])) {
		return call_user_func($GLOBALS['robokassa_test_http_callback'], 'POST', $url, $args);
	}
	return new WP_Error('http_not_mocked', 'HTTP request was not mocked.');
}

function wp_remote_get($url, $args = array()) {
	$GLOBALS['robokassa_test_http_requests'][] = array('method' => 'GET', 'url' => $url, 'args' => $args);
	if (isset($GLOBALS['robokassa_test_http_callback'])) {
		return call_user_func($GLOBALS['robokassa_test_http_callback'], 'GET', $url, $args);
	}
	return new WP_Error('http_not_mocked', 'HTTP request was not mocked.');
}

function wp_remote_retrieve_response_code($response) {
	return isset($response['response']['code']) ? $response['response']['code'] : 0;
}

function wp_remote_retrieve_body($response) {
	return isset($response['body']) ? $response['body'] : '';
}

function wp_schedule_single_event($timestamp, $hook, $args = array()) {
	if (!empty($GLOBALS['robokassa_test_schedule_failure'])) { return false; }
	$GLOBALS['robokassa_test_scheduled_events'][] = compact('timestamp', 'hook', 'args');
	return true;
}

function wp_next_scheduled($hook, $args = array()) {
	$timestamps = array();
	foreach ($GLOBALS['robokassa_test_scheduled_events'] ?? array() as $event) {
		if ($event['hook'] === $hook && $event['args'] === $args) {
			$timestamps[] = $event['timestamp'];
		}
	}
	return $timestamps ? min($timestamps) : false;
}

function wp_schedule_event($timestamp, $recurrence, $hook, $args = array()) {
	$GLOBALS['robokassa_test_scheduled_events'][] = compact('timestamp', 'recurrence', 'hook', 'args');
	return true;
}

function wp_clear_scheduled_hook($hook, $args = array()) {
	$count = 0;
	foreach ($GLOBALS['robokassa_test_scheduled_events'] ?? array() as $key => $event) {
		if ($event['hook'] === $hook && $event['args'] === $args) {
			unset($GLOBALS['robokassa_test_scheduled_events'][$key]);
			$count++;
		}
	}
	$GLOBALS['robokassa_test_scheduled_events'] = array_values($GLOBALS['robokassa_test_scheduled_events'] ?? array());
	return $count;
}

function as_schedule_single_action($timestamp, $hook, $args = array(), $group = '', $unique = false) {
	if (!empty($GLOBALS['robokassa_test_schedule_failure'])) { return false; }
	$GLOBALS['robokassa_test_scheduled_events'][] = compact('timestamp', 'hook', 'args', 'group', 'unique');
	return count($GLOBALS['robokassa_test_scheduled_events']);
}

function absint($value) {
	return abs((int)$value);
}

function site_url($path = '') {
	return 'https://shop.example.test' . $path;
}

function plugin_dir_url($file) {
	return 'https://shop.example.test/wp-content/plugins/robokassa/';
}

function plugin_dir_path($file) {
	return dirname($file) . '/';
}

function plugins_url($path = '', $file = '') {
	return 'https://shop.example.test/wp-content/plugins/robokassa/' . ltrim($path, '/');
}

function admin_url($path = '') {
	return 'https://shop.example.test/wp-admin/' . ltrim($path, '/');
}

function wc_get_checkout_url() {
	return 'https://shop.example.test/checkout/';
}

function wc_add_notice($message, $type = 'success') {
	$GLOBALS['robokassa_test_notices'][] = array('message' => $message, 'type' => $type);
}

function wc_print_notice($message, $type = 'success') {
	echo '<div class="woocommerce-' . htmlspecialchars($type) . '">' . htmlspecialchars($message) . '</div>';
}

function get_page_link($page_id) {
	return $page_id > 0 ? 'https://shop.example.test/?page_id=' . $page_id : false;
}

function wc_get_order($order_id) {
	if (isset($GLOBALS['robokassa_test_refund_orders'][$order_id])) {
		return $GLOBALS['robokassa_test_refund_orders'][$order_id];
	}
	return isset($GLOBALS['robokassa_test_orders'][$order_id])
		? new WC_Order($order_id)
		: false;
}

function wc_get_order_refunds($order_id) {
	return isset($GLOBALS['robokassa_test_refunds'][$order_id])
		? $GLOBALS['robokassa_test_refunds'][$order_id]
		: array();
}

function current_time($type) {
	return $type === 'mysql' ? '2026-07-23 12:00:00' : time();
}

function plugin_basename($file) {
	return basename($file);
}

function wp_unique_id($prefix = '') {
	static $counter = 0;
	$counter++;
	return $prefix . $counter;
}

function WC() {
	return $GLOBALS['robokassa_test_wc'];
}
