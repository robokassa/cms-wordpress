<?php

namespace Automattic\WooCommerce\Blocks\Payments\Integrations {
	if (!class_exists(AbstractPaymentMethodType::class)) {
		abstract class AbstractPaymentMethodType {
			protected $name;
			protected $settings = array();
			public function get_name() { return $this->name; }
		}
	}
}

namespace Automattic\WooCommerce\Blocks\Payments {
	if (!class_exists(PaymentMethodRegistry::class)) {
		class PaymentMethodRegistry {
			public $methods = array();
			public function register($method) { $this->methods[] = $method; }
		}
	}
}

namespace Automattic\WooCommerce\Utilities {
	if (!class_exists(FeaturesUtil::class)) {
		class FeaturesUtil {
			public static $declarations = array();
			public static function declare_compatibility($feature, $file, $enabled) {
				self::$declarations[] = compact('feature', 'file', 'enabled');
			}
		}
	}
}
