<?php

namespace Robokassa\Payment;

class RobokassaPayAPI {

	/**
	 * @var string
	 */
	private $mrh_login;

	/**
	 * @var string
	 */
	private $mrh_pass1;

	/**
	 * @var string
	 */
	private $mrh_pass2;

	/**
	 * @var string
	 */
	private $method;

	/**
	 * @var string
	 */
	private $apiUrl;

	/**
	 * @var string
	 */
	private $reply = '';

	/**
	 * @var string
	 */
	private $request = '';

	/**
	 * @return string
	 */
	public function getReply() {
		return $this->reply;
	}

	/**
	 * @return string
	 */
	public function getRequest() {
		return $this->request;
	}

	/**
	 * @return string
	 */
	public function getSendResult() {
		return wp_json_encode(
			array(
				'request' => $this->request,
				'reply'   => $this->reply,
			)
		);
	}

	/**
	 * @param string $login
	 * @param string $pass1
	 * @param string $pass2
	 * @param string $method
	 */
	public function __construct( $login, $pass1, $pass2, $method = 'md5' ) {
		$this->mrh_login = $login;
		$this->mrh_pass1 = $pass1;
		$this->mrh_pass2 = $pass2;
		$this->method    = $method;

		$this->apiUrl = 'https://auth.robokassa.ru/Merchant/WebService/Service.asmx/';
	}

	/**
	 * @param string $mthd
	 * @param array  $data
	 *
	 * @return array
	 */
	private function sendRequest( $mthd, $data ) {
		return json_decode( $this->parseXmlAndConvertToJson( $this->apiUrl . $mthd . '?' . http_build_query( $data ) ), true );
	}

	/**
	 * Если $receiptJson пустой (то есть имеет значение "[]") - то в формировании сигнатуры
	 * он не использоваться, а если не пустой - используем его json-представление
	 *
	 * @param string $sum
	 * @param string $invId
	 * @param string $receiptJson
	 *
	 * @return string
	 */
	private function getSignatureString( $sum, $invId, $receiptJson ) {
		return Signature::paymentString(
			$this->mrh_login,
			$sum,
			$invId,
			$this->mrh_pass1,
			$receiptJson,
			( new Settings() )->flag( 'robokassa_payment_hold_onoff' ),
			Util::siteUrl( '/?robokassa=result' )
		);
	}

	/**
	 * Генерирует хеш для строки $string с помощью метода $method
	 *
	 * @param string $string
	 * @param string $method
	 *
	 * @return string
	 *
	 * @throws \Exception
	 */
	public function getSignature( $string, $method = 'md5' ) {
		$method = $method === null ? $this->method : $method;
		if ( in_array( $method, array( 'md5', 'ripemd160', 'sha1', 'sha256', 'sha384', 'sha512' ), true ) ) {
			return strtoupper( hash( $method, $string ) );
		}

		throw new \Exception( 'Wrong Signature Method' );
	}

	/**
	 *
	 *
	 * @param float  $sum
	 * @param int    $invId
	 * @param string $invDesc
	 * @param string $test
	 * @param string $incCurrLabel
	 * @param array  $receipt
	 *
	 * @param null   $email
	 * @return string
	 *
	 * @throws \Exception
	 */
	public function createForm(
		$sum,
		$invId,
		$invDesc,
		$test = 'false',
		$incCurrLabel = 'all',
		$receipt = null,
		$email = null,
		$recurring = false
	) {
		// дополнительный контекст читаем без расширения сигнатуры, совместимой с прежними подклассами
		$gatewayId = func_num_args() > 8 ? func_get_arg( 8 ) : null;

		$kzUrl = 'https://auth.robokassa.kz/Merchant/Index.aspx';
		$ruUrl = 'https://auth.robokassa.ru/Merchant/Index.aspx';

		if ( get_option( 'robokassa_country_code' ) === 'RU' ) {
			$paymentUrl = $ruUrl;
		} elseif ( get_option( 'robokassa_country_code' ) === 'KZ' ) {
			$paymentUrl = $kzUrl;
		} else {
			throw new \InvalidArgumentException( 'Не поддерживается выбранная страна магазина Robokassa.' );
		}

		$receiptJson = ( ! empty( $receipt ) && \is_array( $receipt ) )
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- сохраняем точные байты json и кодирование подписываемого чека классической формы
			? \urlencode( \json_encode( $receipt, 256 ) )
			: null;

		$formData = array(
			'MrchLogin'       => $this->mrh_login,
			'OutSum'          => $sum,
			'InvId'           => $invId,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- кодирование параметра должно совпадать с подписываемым значением классической формы
			'ResultUrl2'      => urlencode( Util::siteUrl( '/?robokassa=result' ) ),
			'Desc'            => $invDesc,
			'shp_label'       => 'official_wordpress',
			'Shp_merchant_id' => $this->mrh_login,
			'Shp_order_id'    => $invId,
			'Shp_result_url'  => Util::siteUrl( '/?robokassa=result' ),
			'recurring'       => $recurring ? 'true' : '',
			'SignatureValue'  => $this->getSignature( $this->getSignatureString( $sum, $invId, $receiptJson ), $this->method ),
		);

		if ( ( new Settings() )->flag( 'robokassa_payment_hold_onoff' ) ) {
			$formData['StepByStep'] = 'true';
		}

		if ( $email !== null ) {
			$formData['Email'] = $email;
		}

		$culture = get_option( 'robokassa_culture' );
		if ( $culture !== Helper::CULTURE_AUTO ) {
			$formData['Culture'] = $culture;
		}

		if ( ! empty( $receipt ) ) {
			$formData['Receipt'] = $receiptJson;
		}

		if ( $test === 'true' || $test === true ) {
			$formData['IsTest'] = 1;
		}

		$robokassaEnabled = get_option( 'robokassa_payment_wc_robokassa_enabled' );

		switch ( $robokassaEnabled ) {
			case 'yes':
				$formUrl = $paymentUrl;
				break;
			default:
				throw new \Exception( 'Не ожиданное значение опции "wc_robokassa_enabled"' );
		}

		if ( $gatewayId === null && strpos( (string) $incCurrLabel, 'robokassa' ) === 0 ) {
			$gatewayId = (string) $incCurrLabel;
		}
		if ( $gatewayId === null && function_exists( 'WC' ) && is_object( WC()->session ) ) {
			$gatewayId = (string) WC()->session->get( 'chosen_payment_method' );
		}
		$config = ( new PaymentMethodRegistry() )->config( (string) $gatewayId );
		if ( ! empty( $config['alias'] ) && $gatewayId !== 'robokassa_sbp' ) {
			$formData['IncCurrLabel'] = $config['alias'];
		}
		return ( new PaymentRenderer( $this->mrh_login, $this->mrh_pass1 ) )->render( $formUrl, $formData, (string) $gatewayId );
	}


	/**
	 * @param string $formUrl
	 * @param array $formData
	 *
	 * @return string
	 */


	/**
	 * Отправляет СМС с помощью GET-запроса на робокассу
	 *
	 * @param string $phone
	 * @param string $message
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function sendSms( $phone, $message ) {
		$data = array(
			'login'     => $this->mrh_login,
			'phone'     => $phone,
			'message'   => $message,
			'signature' => $this->getSignature( "$this->mrh_login:$phone:$message:$this->mrh_pass1", $this->method ),
		);

		$url = 'https://services.robokassa.ru/SMS/?' . http_build_query( $data );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			throw new \RuntimeException( 'SMS response is unconfirmed' );
		}
		$body   = wp_remote_retrieve_body( $response );
		$parsed = json_decode( $body, true );
		$this->request = $url;
		$this->reply   = $body;
		if ( ! is_array( $parsed ) || ! array_key_exists( 'result', $parsed ) ) {
			throw new \RuntimeException( 'SMS response is unconfirmed' );
		}
		if ( in_array( $parsed['result'], array( true, 1, '1' ), true ) ) {
			return true;
		}
		if ( in_array( $parsed['result'], array( false, 0, '0' ), true ) ) {
			return false;
		}
		throw new \RuntimeException( 'SMS response is unconfirmed' );
	}

	/**
	 * Запрашивает и парсит в массив все возможные способы оплаты для данного магазина
	 *
	 * @return array
	 */
	public function getCurrLabels() {
		return $this->sendRequest(
			'GetCurrencies',
			array(
				'MerchantLogin' => $this->mrh_login,
				'Language'      => 'ru',
			)
		);
	}

	/**
	 * Парсит XML в JSON
	 *
	 * @param string $url
	 *
	 * @return string
	 */
	public function parseXmlAndConvertToJson( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return 'false';
		}
		$previous = libxml_use_internal_errors( true );
		try {
			$xml = simplexml_load_string( wp_remote_retrieve_body( $response ), 'SimpleXMLElement', LIBXML_NONET );
			return $xml === false ? 'false' : wp_json_encode( $xml, JSON_UNESCAPED_UNICODE );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}


	public function getRecurringPaymentData( $invoiceId, $parentInvoiceId, $amount, $receipt, $description = '' ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- сохраняем точные байты json и прежнее кодирование подписываемого чека повторного платежа
		$receiptJson = ( ! empty( $receipt ) && \is_array( $receipt ) ) ? \urlencode( \json_encode( $receipt, 256 ) ) : null;
		$parts       = array( $this->mrh_login, (string) $amount, (string) $invoiceId );
		if ( $receiptJson !== null ) {
			$parts[] = $receiptJson;
		}
		$parts[] = $this->mrh_pass1;
		$parts   = array_merge( $parts, Signature::pairs( Signature::customParameters( $this->mrh_login, $invoiceId, Util::siteUrl( '/?robokassa=result' ) ) ) );

		$data = array_filter(
			array(
				'MerchantLogin'     => $this->mrh_login,
				'InvoiceID'         => $invoiceId,
				'PreviousInvoiceID' => $parentInvoiceId,
				'Description'       => (string) $description,
				'SignatureValue'    => md5( implode( ':', $parts ) ),
				'OutSum'            => $amount,
				'shp_label'         => 'official_wordpress',
				'Shp_merchant_id'   => $this->mrh_login,
				'Shp_order_id'      => $invoiceId,
				'Shp_result_url'    => Util::siteUrl( '/?robokassa=result' ),
				'Receipt'           => $receiptJson,
			),
			function ( $val ) {
				return $val !== null;
			}
		);

		return $data;
	}
}
