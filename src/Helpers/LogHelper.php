<?php

namespace Art\LibTools\Helpers;

/**
 * Универсальный помощник для логирования.
 * Работает с WooCommerce (если есть) или через системный error_log (как fallback).
 */
class LogHelper {
	
	/**
	 * Запись в лог.
	 *
	 * @param  mixed  $message    Сообщение (строка, массив, объект).
	 * @param  string $level      Уровень (info, error, debug, notice).
	 * @param  string $source     Идентификатор (название плагина/модуля).
	 * @param  string $option_key Ключ опции в БД для проверки чекбокса "Включить дебаг".
	 */
	public static function log( $message, string $level = 'info', string $source = 'skl-general', string $option_key = '' ): void {

		if ( $level !== 'error' && ! empty( $option_key ) ) {
			$settings = get_option( $option_key, [] );

			$is_debug_enabled = is_array( $settings )
				? self::debug_flag_enabled( $settings['debug_logging'] ?? null )
				: self::debug_flag_enabled( $settings );

			if ( ! $is_debug_enabled ) {
				return;
			}
		}
		
		if ( is_array( $message ) || is_object( $message ) ) {
			$message = print_r( $message, true );
		}
		
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, [ 'source' => $source ] );
		} else {
			$log_entry = sprintf( '[%s] [%s] [%s]: %s', date( 'Y-m-d H:i:s' ), strtoupper( $level ), $source, $message );
			error_log( $log_entry );
		}
	}


	/**
	 * Нормализация значения чекбокса «Включить дебаг».
	 *
	 * Хранилища сети пишут флаг в разных форматах: art/settings
	 * Checkbox::sanitize() — bool, WC-чекбокс — 'yes'/'no', легаси — '1'.
	 * Включающие: true, 1, '1', 'yes', 'true' (регистр и пробелы не важны).
	 *
	 * @param  mixed $value Значение флага из опции.
	 */
	protected static function debug_flag_enabled( $value ): bool {

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 1 === (int) $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), [ '1', 'yes', 'true' ], true );
		}

		return false;
	}
}
