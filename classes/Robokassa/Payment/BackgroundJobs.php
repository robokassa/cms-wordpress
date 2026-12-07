<?php

namespace Robokassa\Payment;

class BackgroundJobs {

	const DATA_VERSION     = '2.0.0';
	const VERSION_OPTION   = 'robokassa_data_version';
	const SUSPENDED_OPTION = 'robokassa_suspended_jobs';
	const CATALOG_REFRESH_HOOK = 'robokassa_refresh_currency_labels_now';
	const RESTORE_HOOK    = 'robokassa_restore_pending_jobs';
	const DAILY_HOOK      = 'robokassa_refresh_currency_labels_daily';
	const FINANCIAL_HOOKS = array( 'robokassa_refund_check_event', 'robokassa_cancel_payment_event', 'robokassa_hold_check_event' );

	private $catalog;

	public function __construct( ?CurrencyCatalog $catalog = null ) {
		$this->catalog = $catalog ?: new CurrencyCatalog();
	}

	public function registerHooks() {
		add_action( 'init', array( $this, 'upgrade' ), 5 );
		add_action( 'init', array( $this, 'ensureScheduled' ), 20 );
		add_action( 'action_scheduler_init', array( $this, 'restorePending' ) );
		add_action( self::CATALOG_REFRESH_HOOK, array( $this->catalog, 'refresh' ) );
		add_action( self::RESTORE_HOOK, array( $this, 'restorePending' ) );
	}

	public function upgrade() {
		$version = (string) get_option( self::VERSION_OPTION, '0' );
		if ( version_compare( $version, self::DATA_VERSION, '>=' ) ) {
			return;
		}
		$this->catalog->read();
		if ( ! is_array( get_option( CurrencyCatalog::OPTION, null ) ) && ( new Settings() )->credentials( false )['login'] !== '' && ! wp_next_scheduled( self::CATALOG_REFRESH_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CATALOG_REFRESH_HOOK );
		}
		update_option( self::VERSION_OPTION, self::DATA_VERSION, false );
	}

	public function activate() {
		$this->upgrade();
		$this->ensureScheduled();
	}

	public function ensureScheduled() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::DAILY_HOOK );
		}
		$this->restorePending();
	}

	public function deactivate() {
		$jobs = $this->pendingWpCronJobs();
		if ( $this->actionSchedulerReady() && function_exists( 'as_get_scheduled_actions' ) ) {
			foreach ( self::FINANCIAL_HOOKS as $hook ) {
				$offset = 0;
				do {
					$actions = as_get_scheduled_actions(
						array(
							'hook'     => $hook,
							'status'   => 'pending',
							'per_page' => 100,
							'offset'   => $offset,
						)
					);
					foreach ( $actions as $action ) {
						$date   = $action->get_schedule()->get_date();
						$jobs[] = array(
							'hook'   => $hook,
							'args'   => $action->get_args(),
							'at'     => $date ? $date->getTimestamp() : time(),
							'source' => 'action_scheduler',
							'group'  => $action->get_group(),
						);
					}
					$count   = count( $actions );
					$offset += $count;
				} while ( $count === 100 );
			}
		}
		$existing = get_option( self::SUSPENDED_OPTION, array() );
		$existing = is_array( $existing ) ? $existing : array();
		$jobs     = $this->uniqueJobs( array_merge( $existing, $jobs ) );
		update_option( self::SUSPENDED_OPTION, $jobs, false );
		if ( get_option( self::SUSPENDED_OPTION, null ) === $jobs ) {
			foreach ( $jobs as $job ) {
				if ( ! $this->validJob( $job ) ) {
					continue;
				}
				wp_clear_scheduled_hook( $job['hook'], $job['args'] );
				if ( $this->actionSchedulerReady() && function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( $job['hook'], $job['args'], $job['group'] ?? 'robokassa' );
				}
			}
		}
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::CATALOG_REFRESH_HOOK );
		wp_clear_scheduled_hook( self::RESTORE_HOOK );
	}

	public function restorePending() {
		$jobs = get_option( self::SUSPENDED_OPTION, array() );
		if ( ! is_array( $jobs ) || ! $jobs ) {
			return;
		}
		$remaining = array();
		foreach ( $jobs as $job ) {
			if ( ! $this->validJob( $job ) ) {
				$remaining[] = $job;
				continue;
			}
			$timestamp = max( time() + 5, (int) $job['at'] );
			$group     = isset( $job['group'] ) ? (string) $job['group'] : 'robokassa';
			if ( $this->actionSchedulerReady() && function_exists( 'as_next_scheduled_action' ) ) {
				$scheduled = as_next_scheduled_action( $job['hook'], $job['args'], $group );
				if ( ! $scheduled ) {
					$scheduled = as_schedule_single_action( $timestamp, $job['hook'], $job['args'], $group, true );
				}
			} else {
				$scheduled = wp_next_scheduled( $job['hook'], $job['args'] );
				if ( ! $scheduled ) {
					$scheduled = wp_schedule_single_event( $timestamp, $job['hook'], $job['args'] );
				}
			}
			if ( ! $scheduled || is_wp_error( $scheduled ) ) {
				$remaining[] = $job;
			}
		}
		update_option( self::SUSPENDED_OPTION, $remaining, false );
		if ( array_filter( $remaining, array( $this, 'validJob' ) ) && ! wp_next_scheduled( self::RESTORE_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RESTORE_HOOK );
		}
	}

	private function actionSchedulerReady() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'did_action' ) && did_action( 'action_scheduler_init' ) > 0;
	}

	private function pendingWpCronJobs() {
		$jobs = array();
		$cron = get_option( 'cron', array() );
		foreach ( is_array( $cron ) ? $cron : array() as $timestamp => $hooks ) {
			if ( ! is_numeric( $timestamp ) || ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( self::FINANCIAL_HOOKS as $hook ) {
				foreach ( $hooks[ $hook ] ?? array() as $event ) {
					if ( isset( $event['args'] ) && is_array( $event['args'] ) ) {
						$jobs[] = array(
							'hook'   => $hook,
							'args'   => $event['args'],
							'at'     => (int) $timestamp,
							'source' => 'wp_cron',
							'group'  => 'robokassa',
						);
					}
				}
			}
		}
		return $jobs;
	}

	private function uniqueJobs( array $jobs ) {
		$result = array();
		foreach ( $jobs as $job ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- сериализация только для хеша аргументов cron, обратного unserialize нет
			$key = hash( 'sha256', serialize( array( $job['hook'] ?? '', $job['args'] ?? array() ) ) );
			if ( ! isset( $result[ $key ] ) || ( $job['at'] ?? PHP_INT_MAX ) < ( $result[ $key ]['at'] ?? PHP_INT_MAX ) ) {
				$result[ $key ] = $job;
			}
		}
		return array_values( $result );
	}

	private function validJob( $job ) {
		return is_array( $job ) && in_array( $job['hook'] ?? '', self::FINANCIAL_HOOKS, true )
			&& isset( $job['args'], $job['at'] ) && is_array( $job['args'] ) && is_numeric( $job['at'] );
	}
}
