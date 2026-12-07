<?php

namespace Robokassa\Tests\Unit;

use Robokassa\Payment\MarkingManager;
use Robokassa\Payment\PaymentContext;
use Robokassa\Tests\Support\TestCase;

require_once dirname(__DIR__) . '/Support/MarkingOrderFixtures.php';

class MarkingAdminCoverageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'yes', 'robokassa_payment_MerchantLogin' => 'merchant'));
		$GLOBALS['robokassa_test_order_items'] = array();
		$GLOBALS['robokassa_test_order_item_reads'] = array();
		$GLOBALS['robokassa_test_capability_checks'] = array();
		unset($GLOBALS['theorder'], $GLOBALS['order']);
	}

	protected function tearDown(): void {
		unset($GLOBALS['theorder'], $GLOBALS['order'], $GLOBALS['robokassa_test_order_items'], $GLOBALS['robokassa_test_order_item_reads']);
		parent::tearDown();
	}

	public function testAjaxReadKeepsRawMarkingBytesInBase64Transport(): void {
		$code = "01046ABC\x1D91def";
		$item = $this->item(array($code, ''));
		$response = $this->response(function () { \robokassa_payment_ajax_get_marking_codes(); });
		$this->assertTrue($response->success);
		$this->assertSame(array('itemId' => 7, 'name' => 'товар <проверка>', 'quantity' => 2, 'codes' => array(base64_encode($code), '')), $response->data);
		$this->assertSame(array($code, ''), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame(array(7), $GLOBALS['robokassa_test_order_item_reads']);
		$this->assertSame(array(array('capability' => 'edit_shop_order', 'args' => array(42))), $GLOBALS['robokassa_test_capability_checks']);
	}

	public function testAjaxSavePreservesPhysicalCodeAndEmptyUnfilledSlot(): void {
		$item = $this->item(array('old-1', 'old-2'));
		$code = "01046\x1D91raw";
		$_POST['codes'] = array(base64_encode($code), '');
		$response = $this->response(function () { \robokassa_payment_ajax_save_marking_codes(); });
		$this->assertTrue($response->success);
		$this->assertSame(array('filled' => 1, 'quantity' => 2), $response->data);
		$this->assertSame(array($code, ''), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame(array(array('capability' => 'edit_shop_order', 'args' => array(42))), $GLOBALS['robokassa_test_capability_checks']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	/** @dataProvider rejectedCodeLists */
	public function testAjaxRejectedCodeListDoesNotReplaceSavedPhysicalCodes($codes, string $message): void {
		$item = $this->item(array('old-1', 'old-2'));
		$_POST['codes'] = $codes;
		$response = $this->response(function () { \robokassa_payment_ajax_save_marking_codes(); });
		$this->assertFalse($response->success);
		$this->assertSame(422, $response->status);
		$this->assertStringContainsString($message, $response->data['message']);
		$this->assertSame(array('old-1', 'old-2'), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function rejectedCodeLists(): array {
		return array(
			'non-array' => array('invalid', 'Некорректный список'),
			'bad base64' => array(array('%%%', base64_encode('valid')), 'неверный формат'),
			'invalid bytes' => array(array(base64_encode("a\0b"), base64_encode('valid')), 'неверный формат'),
			'wrong count' => array(array(base64_encode('one')), 'Ожидалось кодов: 2'),
			'duplicate physical code' => array(array(base64_encode('same'), base64_encode('same')), 'Один код нельзя использовать'),
		);
	}

	/** @dataProvider ajaxMethods */
	public function testAjaxNonceFailurePreventsOrderItemAccess(string $method): void {
		$item = $this->item(array('old-1', 'old-2'));
		$GLOBALS['robokassa_test_nonce_valid'] = false;
		try {
			(new MarkingManager())->$method();
			$this->fail('ajax без nonce не должен исполняться');
		} catch (\Robokassa_Test_Wp_Die $error) {
			$this->assertSame(403, $error->status);
		}
		$this->assertSame(array(), $GLOBALS['robokassa_test_order_item_reads']);
		$this->assertSame(array('old-1', 'old-2'), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
	}

	/** @dataProvider ajaxMethods */
	public function testAjaxRequiresOrderEditingCapability(string $method): void {
		$item = $this->item(array('old-1', 'old-2'));
		$GLOBALS['robokassa_test_current_user_can'] = false;
		$response = $this->response(function () use ($method) { (new MarkingManager())->$method(); });
		$this->assertFalse($response->success);
		$this->assertSame(403, $response->status);
		$this->assertStringContainsString('Недостаточно прав', $response->data['message']);
		$this->assertSame(array('old-1', 'old-2'), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
	}

	/** @dataProvider ajaxMethods */
	public function testReadOnlyUserCannotAccessMarkingAndChecksTargetOrderCapability(string $method): void {
		$item = $this->item(array('old-1', 'old-2'));
		$GLOBALS['robokassa_test_current_user_can'] = array('read' => true);
		$response = $this->response(function () use ($method) { (new MarkingManager())->$method(); });
		$this->assertFalse($response->success);
		$this->assertSame(403, $response->status);
		$this->assertStringContainsString('Недостаточно прав', $response->data['message']);
		$this->assertSame(array(
			array('capability' => 'edit_shop_order', 'args' => array(42)),
			array('capability' => 'edit_shop_orders', 'args' => array()),
		), $GLOBALS['robokassa_test_capability_checks']);
		$this->assertSame(array('old-1', 'old-2'), $item->get_meta(MarkingManager::ORDER_ITEM_CODES_META_KEY));
		$this->assertSame(array(), $GLOBALS['robokassa_test_http_requests']);
	}

	public static function ajaxMethods(): array {
		return array(array('ajaxGetCodes'), array('ajaxSaveCodes'));
	}

	public function testAjaxRejectsMissingAndUnmarkedOrderItems(): void {
		$this->item(array('old-1', 'old-2'));
		unset($_POST['itemId']);
		$missing = $this->response(function () { \robokassa_payment_ajax_get_marking_codes(); });
		$this->assertSame(404, $missing->status);
		$this->assertFalse($missing->success);
		$_POST['itemId'] = 8;
		$GLOBALS['robokassa_test_order_items'][8] = new \WC_Order_Item_Product(null, 1, 10, array(), 8);
		$unmarked = $this->response(function () { \robokassa_payment_ajax_save_marking_codes(); });
		$this->assertSame(404, $unmarked->status);
		$this->assertStringContainsString('не требует маркировки', $unmarked->data['message']);
	}

	public function testMarkingAssetsAreScopedToOrderEditorAndSavedPaymentRegion(): void {
		$item = $this->item(array('one', 'two'));
		$order = $item->get_order();
		$this->assertIsArray((new PaymentContext())->prepare($order, 'robokassa'));
		$GLOBALS['robokassa_test_screen'] = (object) array('id' => 'woocommerce_page_wc-orders');
		$_GET['id'] = 42;
		$this->setOptions(array(MarkingManager::OPTION_ENABLED => 'no', 'robokassa_country_code' => 'KZ'));
		$manager = new MarkingManager();
		\robokassa_payment_enqueue_marking_assets();
		$this->assertArrayHasKey('robokassa-admin-marking', $GLOBALS['robokassa_test_enqueued_scripts']);
		$script = $GLOBALS['robokassa_test_enqueued_scripts']['robokassa-admin-marking'];
		$this->assertStringEndsWith('/assets/js/admin-marking.js', $script['src']);
		$this->assertSame(array('jquery'), $script['deps']);
		$this->assertTrue($script['inFooter']);
		$this->assertArrayHasKey('robokassa-admin-marking', $GLOBALS['robokassa_test_enqueued_styles']);
		$data = $GLOBALS['robokassa_test_localized_scripts']['robokassa-admin-marking']['robokassaMarking'];
		$this->assertSame(admin_url('admin-ajax.php'), $data['ajaxUrl']);
		$this->assertSame(wp_create_nonce(MarkingManager::AJAX_NONCE_ACTION), $data['nonce']);
		ob_start();
		\robokassa_payment_render_marking_modal();
		$html = ob_get_clean();
		$this->assertStringContainsString('role="dialog"', $html);
		$this->assertStringContainsString('aria-modal="true"', $html);
		$this->assertStringContainsString('robokassa-marking-save', $html);
		$this->assertStringContainsString('robokassa-marking-fields', $html);
	}

	/** @dataProvider unrelatedScreens */
	public function testUnrelatedAdminScreenDoesNotRenderOrEnqueueMarking(?string $screenId): void {
		$GLOBALS['robokassa_test_screen'] = $screenId === null ? null : (object) array('id' => $screenId);
		$manager = new MarkingManager();
		\robokassa_payment_enqueue_marking_assets();
		ob_start();
		\robokassa_payment_render_marking_modal();
		$this->assertSame('', ob_get_clean());
		$this->assertSame(array(), $GLOBALS['robokassa_test_enqueued_scripts']);
		$this->assertSame(array(), $GLOBALS['robokassa_test_enqueued_styles']);
	}

	public static function unrelatedScreens(): array {
		return array(array(null), array('product'), array('dashboard'));
	}

	private function item(array $codes): \WC_Order_Item_Product {
		$item = new \WC_Order_Item_Product(null, 2, 100, array(MarkingManager::ORDER_ITEM_REQUIRED_META_KEY => 'yes', MarkingManager::ORDER_ITEM_CODES_META_KEY => $codes), 7, 'товар <проверка>');
		$GLOBALS['robokassa_test_orders'][42] = array('id' => 42, 'total' => 100, 'currency' => 'RUB', 'payment_method' => 'robokassa', 'items' => array($item));
		wc_get_order(42);
		$GLOBALS['robokassa_test_order_items'][7] = $item;
		$_POST = array('itemId' => 7, 'nonce' => wp_create_nonce(MarkingManager::AJAX_NONCE_ACTION));
		return $item;
	}

	private function response(callable $callback): \Robokassa_Test_Json_Response {
		try {
			$callback();
		} catch (\Robokassa_Test_Json_Response $response) {
			return $response;
		}
		$this->fail('ajax должен завершиться ответом json');
	}
}
