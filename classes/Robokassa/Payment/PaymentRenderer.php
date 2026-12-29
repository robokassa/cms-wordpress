<?php

namespace Robokassa\Payment;

class PaymentRenderer {

	private const SBP_QR_SIZE = 280;

	private $mrh_login;
	private $mrh_pass1;

	public function __construct( $login, $password ) {
		$this->mrh_login = (string) $login;
		$this->mrh_pass1 = (string) $password;
	}

	public function render( $formUrl, array $formData, $chosenMethod ) {

		if ( $chosenMethod === 'robokassa_sbp' ) {
			return $this->renderSbpPayment( $formData );
		}

		if ( get_option( 'robokassa_iframe' ) ) {
			return $this->renderIframePayment( $formData );
		}

		if ( $this->isDirectPaymentMethod( $chosenMethod ) ) {
			return $this->renderDirectPayment( $chosenMethod, $formData );
		}

		return $this->renderAutoSubmitForm( $formUrl, $formData );
	}

	private function renderIframePayment( array $formData ) {
		$scriptUrl = $this->getIframeScriptUrl();
		$params    = $this->buildPaymentPayload( $formData );

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- фрагмент формы используется также вне цикла wp_head и wp_footer
		$script  = '<script type="text/javascript" src="' . esc_url( $scriptUrl ) . '"></script>';
		$script .= '<script type="text/javascript">';
		$script .= 'document.addEventListener("DOMContentLoaded", function(){';
		$script .= 'if (window.Robokassa && typeof window.Robokassa.StartPayment === "function") {';
		$script .= 'window.Robokassa.StartPayment(' . $params . ');';
		$script .= '}';
		$script .= '});';
		$script .= '</script>';

		return $this->buildRedirectNotice() . $script;
	}

	private function renderDirectPayment( $chosenMethod, array $formData ) {
		$label = $this->getDirectPaymentLabel( $chosenMethod );

		if ( $label !== '' ) {
			$formData['IncCurrLabel'] = $label;
		}

		$params = $this->buildPaymentPayload( $formData );
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- самостоятельная форма должна загрузить клиент провайдера
		$script  = '<script type="text/javascript" src="https://auth.robokassa.ru/Merchant/PaymentForm/DirectPayment.js"></script>';
		$script .= '<script type="text/javascript">';
		$script .= 'document.addEventListener("DOMContentLoaded", function(){';
		$script .= 'if (window.Robo && window.Robo.directPayment && typeof window.Robo.directPayment.startOp === "function") {';
		$script .= 'window.Robo.directPayment.startOp(' . $params . ');';
		$script .= '}';
		$script .= '});';
		$script .= '</script>';

		return $this->buildRedirectNotice() . $script;
	}

	private function renderSbpPayment( array $formData ) {
		$scriptUrl   = 'https://auth.robokassa.ru/merchant/bundle/robokassa-iframe-badge.js';
		$containerId = $this->generateHtmlId( 'robokassa-sbp-qr-' );
		$options     = $this->buildSbpOptions( $formData, $containerId );

		$html  = '<div class="robokassa-sbp-wrapper">';
		$html .= $this->buildSbpNotice();
		$html .= '<div class="robokassa-sbp-card">';
		$html .= '<div class="robokassa-sbp-card-label">' . esc_html__( 'QR-код для оплаты', 'robokassa' ) . '</div>';
		$html .= '<div class="robokassa-sbp-card-caption">' . esc_html__( 'Откройте банковское приложение и отсканируйте код.', 'robokassa' ) . '</div>';
		$html .= '<div class="robokassa-sbp-qr-shell">';
		$html .= '<div id="' . esc_attr( $containerId ) . '" class="robokassa-sbp-qr" style="width: ' . self::SBP_QR_SIZE . 'px"></div>';
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- самостоятельная форма должна загрузить клиент провайдера
		$html .= '<script type="text/javascript" src="' . esc_url( $scriptUrl ) . '"></script>';
		$html .= '<script type="text/javascript">';
		$html .= 'document.addEventListener("DOMContentLoaded", function(){';
		$html .= 'if (window.Robokassa && window.Robokassa.pay && typeof window.Robokassa.pay.startOp === "function") {';
		$html .= 'window.Robokassa.pay.startOp(' . $options . ');';
		$html .= '}';
		$html .= '});';
		$html .= '</script>';

		return $html;
	}

	private function buildSbpNotice() {
		$notice  = '<div class="robokassa-sbp-notice" role="status" aria-live="polite">';
		$notice .= '<p class="robokassa-sbp-title">' . esc_html__( 'Оплата через СБП', 'robokassa' ) . '</p>';
		$notice .= '<p class="robokassa-sbp-message">';
		$notice .= esc_html__( 'Сейчас вам отобразится QR-код для оплаты. Отсканируйте его в банковском приложении, чтобы завершить заказ.', 'robokassa' );
		$notice .= '</p>';
		$notice .= '</div>';

		return $notice;
	}

	private function buildSbpOptions( array $formData, $containerId ) {

		if ( ! isset( $formData['OutSum'], $formData['InvId'], $formData['Email'], $formData['MrchLogin'] ) ) {
			throw new \InvalidArgumentException( 'Missing required SBP fields' );
		}

		$outSum = (string) $formData['OutSum'];
		$invId  = (string) $formData['InvId'];

		$receipt = '';
		if ( ! empty( $formData['Receipt'] ) ) {
			$receipt = urldecode( (string) $formData['Receipt'] );
		}

		$signData = array(
			'OutSum' => $outSum,
			'InvId'  => $invId,
		);

		if ( $receipt !== '' ) {
			$signData['Receipt'] = rawurlencode( $receipt );
		}

		$options = array(
			'paymentMethod'   => 'SBP',
			'email'           => (string) $formData['Email'],
			'merchantLogin'   => (string) $formData['MrchLogin'],
			'outSum'          => $outSum,
			'invId'           => (int) $invId,
			'signature'       => $this->buildSbpSignature( $signData ),
			'shp_label'       => 'official_wordpress',
			'Shp_merchant_id' => $this->mrh_login,
			'Shp_order_id'    => (int) $invId,
			'Shp_result_url'  => ( Util::siteUrl( '/?robokassa=result' ) ),
			'onpaymentlink'   => '__ROBO_SBPPAYMENTLINK__',
			'qrContainerId'   => $containerId,
			'qrContainerSize' => self::SBP_QR_SIZE,
		);

		if ( $receipt !== '' ) {
			$options['receipt'] = $receipt;
		}

		return $this->buildSbpOptionsScript( $options );
	}

	private function buildSbpOptionsScript( array $options ) {
		$json = wp_json_encode( $options, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		if ( ! is_string( $json ) ) {
			return '{}';
		}

		$callback = 'function(url){ window.robokassaSbpLink = url; return url; }';

		return str_replace( '"__ROBO_SBPPAYMENTLINK__"', $callback, $json );
	}

	private function buildSbpSignature( array $formData ) {
		$outSum  = (string) ( $formData['OutSum'] ?? '' );
		$invId   = (string) ( $formData['InvId'] ?? '' );
		$receipt = isset( $formData['Receipt'] ) ? urldecode( (string) $formData['Receipt'] ) : '';

		$parts = array( $this->mrh_login, $outSum, $invId );

		if ( $receipt !== '' ) {
			$parts[] = $receipt;
		}

		$parts[] = $this->mrh_pass1;

		$parts = array_merge( $parts, Signature::pairs( Signature::customParameters( $this->mrh_login, $invId, Util::siteUrl( '/?robokassa=result' ) ) ) );

		return md5( implode( ':', $parts ) );
	}

	private function renderAutoSubmitForm( $formUrl, array $formData ) {
		$formId   = $this->generateHtmlId( 'robokassa-payment-form-' );
		$manualId = $this->generateHtmlId( 'robokassa-redirect-manual-' );
		$wrapper  = $this->formatHtmlAttributes(
			array(
				'class'             => 'robokassa-redirect-wrapper',
				'data-form-id'      => $formId,
				'data-manual-id'    => $manualId,
				'data-manual-delay' => '6000',
				'data-submit-delay' => '200',
			)
		);

		$form  = '<div ' . $wrapper . '>';
		$form .= $this->buildRedirectNotice( $manualId, $formUrl, $formId );
		$form .= $this->buildAutoSubmitFormHtml( $formUrl, $formData, $formId );
		$form .= '</div>';

		return $form;
	}

	private function buildRedirectNotice( $manualId = '', $formUrl = '', $formId = '' ) {
		$messages = $this->getRedirectNoticeMessages();

		$notice  = '<div class="robokassa-redirect-notice" role="status" aria-live="polite">';
		$notice .= '<p class="robokassa-redirect-title">' . esc_html( $messages['title'] ) . '</p>';
		$notice .= '<div class="robokassa-redirect-status">';
		$notice .= '<span class="robokassa-redirect-loader" aria-hidden="true"></span>';
		$notice .= '<p class="robokassa-redirect-message">' . esc_html( $messages['message'] ) . '</p>';
		$notice .= '</div>';
		if ( $manualId !== '' && $formId !== '' ) {
			$notice .= '<button type="submit" class="button robokassa-redirect-manual" id="' . esc_attr( $manualId ) . '" form="' . esc_attr( $formId ) . '">' . esc_html__( 'Перейти к оплате', 'robokassa' ) . '</button>';
		}

		$notice .= '</div>';

		return $notice;
	}

	private function getRedirectNoticeMessages() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();

		if ( strpos( (string) $locale, 'ru' ) === 0 ) {
			return array(
				'title'   => __( 'Спасибо за ваш заказ!', 'robokassa' ),
				'message' => __( 'Пожалуйста, подождите, выполняется перенаправление на страницу оплаты.', 'robokassa' ),
			);
		}

		return array(
			'title'   => __( 'Thank you for your order!', 'robokassa' ),
			'message' => __( 'Please wait while we redirect you to the payment page.', 'robokassa' ),
		);
	}

	private function buildAutoSubmitFormHtml( $formUrl, array $formData, $formId ) {
		$attributes = $this->formatHtmlAttributes(
			array(
				'action' => $formUrl,
				'method' => 'POST',
				'id'     => $formId,
			)
		);
		$form       = '<form ' . $attributes . '>';
		$form      .= $this->buildFormInputs( $formData );
		$form      .= '<noscript><button type="submit">' . esc_html__( 'Перейти к оплате', 'robokassa' ) . '</button></noscript>';
		$form      .= '</form>';

		return $form;
	}

	private function buildFormInputs( array $formData ) {
		$inputs = '';

		foreach ( $formData as $inputName => $inputValue ) {
			$value   = htmlspecialchars( $inputValue, ENT_COMPAT, 'UTF-8' );
			$inputs .= '<input type="hidden" name="' . esc_attr( $inputName ) . '" value="' . $value . '">';
		}

		return $inputs;
	}

	private function generateHtmlId( $prefix ) {
		if ( function_exists( 'wp_unique_id' ) ) {
			return wp_unique_id( $prefix );
		}

		return $prefix . uniqid();
	}

	private function formatHtmlAttributes( array $attributes ) {
		$result = array();

		foreach ( $attributes as $name => $value ) {
			$result[] = $name . '="' . esc_attr( $value ) . '"';
		}

		return implode( ' ', $result );
	}

	private function isDirectPaymentMethod( $chosenMethod ) {
		return in_array(
			$chosenMethod,
			array(
				'robokassa_podeli',
				'robokassa_credit',
				'robokassa_mokka',
				'robokassa_split',
			),
			true
		);
	}

	private function getDirectPaymentLabel( $chosenMethod ) {
		$config = ( new PaymentMethodRegistry() )->config( $chosenMethod );
		return isset( $config['alias'] ) ? $config['alias'] : '';
	}

	private function buildPaymentPayload( array $formData ) {
		$payload = array();

		foreach ( $formData as $inputName => $inputValue ) {
			$payload[ $inputName ] = $inputValue;
		}

		$json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		if ( ! is_string( $json ) ) {
			return '{}';
		}

		return $json;
	}

	private function getIframeScriptUrl() {
		if ( get_option( 'robokassa_country_code' ) === 'KZ' ) {
			return 'https://auth.robokassa.kz/Merchant/bundle/robokassa_iframe.js';
		}

		return 'https://auth.robokassa.ru/Merchant/bundle/robokassa_iframe.js';
	}
}
