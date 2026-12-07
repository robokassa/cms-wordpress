<?php

namespace Robokassa\Payment;

class AdminSettings {

	private $settings;

	public function __construct( ?Settings $settings = null ) {
		$this->settings = $settings ?: new Settings();
	}

	public function registerHooks() {
		add_action( 'admin_init', array( $this->settings, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
		add_action( 'admin_notices', array( $this, 'renderNotices' ) );
		add_action( 'updated_option', array( $this, 'optionUpdated' ), 10, 3 );
		add_action( 'added_option', array( $this, 'optionAdded' ), 10, 2 );
	}

	public function registerMenu() {
		add_submenu_page( 'woocommerce', 'Настройки Робокассы', 'Настройки Робокассы', 'manage_options', 'robokassa_payment_main_settings_rb', 'robokassa_payment_main_settings' );
		foreach ( array(
			'robokassa_payment_main_rb'      => array( 'Основные настройки', 'robokassa_payment_main_settings' ),
			'robokassa_payment_sms_rb'       => array( 'Настройки СМС', 'robokassa_payment_sms_settings' ),
			'robokassa_payment_YMLGenerator' => array( 'Генерировать YML', array( $this, 'renderUnavailableYml' ) ),
			'robokassa_payment_registration' => array( 'Регистрация', 'robokassa_payment_reg' ),
			'robokassa_payment_credit'       => array( 'Виджет и бейдж Robokassa', 'robokassa_payment_credit' ),
		) as $slug => $page ) {
			add_submenu_page( 'main_settings_rb.php', $page[0], $page[0], 'manage_options', $slug, $page[1] );
		}
	}

	public function enqueueAssets() {
		$page = $this->currentPage();
		if ( $page === '' || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$this->enqueueStyle( 'robokassa_payment_admin_style_menu', 'assets/css/admin-style.css' );
		$this->enqueueScript( 'robokassa_payment_clipboard', 'assets/js/clipboard.min.js' );
		$this->enqueueScript( 'robokassa_payment_admin_config', 'assets/js/admin-config.js', array( 'jquery', 'robokassa_payment_clipboard' ) );
		if ( $page === 'robokassa_payment_sms_rb' ) {
			$this->enqueueScript( 'robokassa_payment_admin_sms_settings', 'assets/js/admin-sms-settings.js', array( 'jquery' ) );
		} elseif ( in_array( $page, array( 'robokassa_payment_main_settings_rb', 'robokassa_payment_main_rb', 'robokassa_payment_credit' ), true ) ) {
			$this->enqueueScript( 'robokassa_payment_admin_main_payment', 'assets/js/admin-payment.js', array( 'jquery' ) );
		}
	}

	public function optionUpdated( $key, $oldValue, $value ) {
		if ( $oldValue !== $value ) {
			$this->scheduleCatalogRefresh( $key );
		}
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- сохраняем сигнатуру callback для added_option
	public function optionAdded( $key, $value ) {
		$this->scheduleCatalogRefresh( $key );
	}

	public function renderNotices() {
		if ( $this->currentPage() === '' || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		settings_errors();
		if ( get_option( 'robokassa_currency_labels_last_error', false ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'Robokassa: не удалось обновить способы оплаты. Проверьте идентификатор магазина и доступность API. Последние корректные данные сохранены.' ) . '</p></div>';
		}
	}

	public function renderUnavailableYml() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html( 'Экспорт YML Robokassa' ) . '</h1><div class="notice notice-warning inline"><p>';
		echo esc_html( 'Экспорт YML недоступен: в установленной версии плагина отсутствует реализация генератора. Платежи и чеки продолжают работать.' );
		echo '</p></div></div>';
	}

	private function currentPage() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- читаем только разрешённую страницу настроек без изменения данных
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		return in_array( $page, array( 'robokassa_payment_main_settings_rb', 'robokassa_payment_main_rb', 'robokassa_payment_sms_rb', 'robokassa_payment_YMLGenerator', 'robokassa_payment_registration', 'robokassa_payment_credit' ), true ) ? $page : '';
	}

	private function scheduleCatalogRefresh( $key ) {
		if ( ! in_array( $key, array( 'robokassa_payment_MerchantLogin', 'robokassa_country_code' ), true ) ) {
			return;
		}
		if ( ! wp_next_scheduled( BackgroundJobs::CATALOG_REFRESH_HOOK ) ) {
			wp_schedule_single_event( time() + 5, BackgroundJobs::CATALOG_REFRESH_HOOK );
		}
	}

	private function enqueueScript( $handle, $path, array $dependencies = array() ) {
		$root = dirname( __DIR__, 3 );
		wp_enqueue_script( $handle, plugins_url( $path, $root . '/wp_robokassa.php' ), $dependencies, (string) filemtime( $root . '/' . $path ), true );
	}

	private function enqueueStyle( $handle, $path ) {
		$root = dirname( __DIR__, 3 );
		wp_enqueue_style( $handle, plugins_url( $path, $root . '/wp_robokassa.php' ), array(), (string) filemtime( $root . '/' . $path ) );
	}
}
