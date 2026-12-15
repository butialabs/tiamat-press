<?php
/**
 * Tiamat signatures (imgproxy compatible) and encrypted paths.
 *
 * @package Tiamat
 */

declare( strict_types = 1 );

namespace Tiamat\Url;

defined( 'ABSPATH' ) || exit;

final class Signer {

	private const NONCE = 12;
	private const TAG   = 16;

	/**
	 * @param string $key     Signing key, binary. Empty means unsigned.
	 * @param string $salt    Signing salt, binary.
	 * @param string $enc_key 32-byte encryption key, binary. Empty leaves paths readable.
	 */
	public function __construct( private string $key, private string $salt, private string $enc_key = '' ) {}

	/**
	 * @param string $key     Hex.
	 * @param string $salt    Hex.
	 * @param string $enc_key Hex.
	 */
	public static function from_hex( string $key, string $salt, string $enc_key = '' ): self {
		return new self( self::unhex( $key ), self::unhex( $salt ), self::unhex( $enc_key ) );
	}

	/**
	 * @param string $hex Hex string.
	 */
	public static function is_hex( string $hex ): bool {
		return '' !== $hex && 0 === strlen( $hex ) % 2 && ctype_xdigit( $hex );
	}

	/**
	 * @param string $path "/options/path", escaped exactly as it goes in the URL.
	 */
	public function sign( string $path ): string {
		if ( '' === $this->key ) {
			return '_';
		}

		return self::base64( hash_hmac( 'sha256', $this->salt . $path, $this->key, true ) );
	}

	/**
	 * The /info endpoint has its own signatures.
	 *
	 * @param string $path "/path", escaped.
	 */
	public function sign_info( string $path ): string {
		return $this->sign( "info\0" . $path );
	}

	public function encrypts(): bool {
		return 32 === strlen( $this->enc_key );
	}

	/**
	 * The nonce comes from the path, so one path always gives one URL.
	 *
	 * @param string $path Relative path, not escaped.
	 */
	public function encrypt( string $path ): string {
		$nonce = substr( hash_hmac( 'sha256', "tiamat-path-nonce\0" . $path, $this->enc_key, true ), 0, self::NONCE );
		$tag   = '';
		$data  = openssl_encrypt( $path, 'aes-256-gcm', $this->enc_key, OPENSSL_RAW_DATA, $nonce, $tag, '', self::TAG );

		return self::base64( $nonce . $data . $tag );
	}

	/**
	 * @param string $encoded Encrypted path.
	 */
	public function decrypt( string $encoded ): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- URL-safe ciphertext.
		$raw = base64_decode( strtr( $encoded, '-_', '+/' ), true );

		if ( ! $this->encrypts() || false === $raw || strlen( $raw ) < self::NONCE + self::TAG ) {
			return null;
		}

		$path = openssl_decrypt(
			substr( $raw, self::NONCE, -self::TAG ),
			'aes-256-gcm',
			$this->enc_key,
			OPENSSL_RAW_DATA,
			substr( $raw, 0, self::NONCE ),
			substr( $raw, -self::TAG )
		);

		return false === $path ? null : $path;
	}

	/**
	 * @param string $hex Hex string.
	 */
	private static function unhex( string $hex ): string {
		return self::is_hex( $hex ) ? (string) hex2bin( $hex ) : '';
	}

	/**
	 * @param string $bin Binary string.
	 */
	private static function base64( string $bin ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe signature.
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}
}
