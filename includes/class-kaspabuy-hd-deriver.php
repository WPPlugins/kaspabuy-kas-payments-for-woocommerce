<?php
/**
 * Kaspa generation-1 HD public-key derivation.
 *
 * Follows the Rusty Kaspa path from an account kpub through receive
 * branch 0 to the requested address index.
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validate account public keys and derive Kaspa mainnet receiving addresses.
 */
final class KaspaBuy_HD_Deriver {

	/** Mainnet extended public key version bytes. */
	const KPUB_VERSION = "\x03\x8f\x33\x2e";

	/** Characters used to encode the address payload and checksum. */
	const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

	/**
	 * Cached curve parameters in decimal notation.
	 *
	 * @var string[]|null
	 */
	private static $curve;

	/**
	 * Check whether the required BCMath functions are available.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		return function_exists( 'bcadd' ) && function_exists( 'bcpowmod' );
	}

	/**
	 * Check the encoding and account depth of a mainnet kpub.
	 *
	 * @param string $kpub Extended public key.
	 * @return bool Whether the key passed the decoding checks.
	 */
	public static function validate_kpub( $kpub ) {
		try {
			self::decode_kpub( $kpub );
			return true;
		} catch ( Exception $exception ) {
			return false;
		}
	}

	/**
	 * Derive a mainnet receive address from an account-level kpub.
	 *
	 * @param string $kpub Account kpub at m/44'/111111'/account'.
	 * @param int    $index Receive address index.
	 * @return string
	 * @throws RuntimeException On invalid input or unavailable crypto support.
	 */
	public static function derive_receive_address( $kpub, $index ) {
		if ( ! self::is_supported() ) {
			throw new RuntimeException( 'The PHP BCMath extension is required for Kaspa HD address derivation.' );
		}

		$index = (int) $index;
		if ( $index < 0 || $index > 0x7fffffff ) {
			throw new RuntimeException( 'Kaspa address index is out of range.' );
		}

		$extended = self::decode_kpub( $kpub );
		$receive  = self::derive_public_child( $extended['public_key'], $extended['chain_code'], 0 );
		$child    = self::derive_public_child( $receive['public_key'], $receive['chain_code'], $index );
		$x_only   = substr( $child['public_key'], 1, 32 );

		return self::encode_address( $x_only, 'kaspa', 0 );
	}

	/**
	 * Extract the public key and chain code from an account kpub.
	 *
	 * @param string $kpub Extended public key.
	 * @return string[] Binary chain code and compressed public key.
	 * @throws RuntimeException If the key fails the format or checksum checks.
	 */
	private static function decode_kpub( $kpub ) {
		$kpub = trim( (string) $kpub );
		if ( '' === $kpub || 0 !== strpos( $kpub, 'kpub' ) ) {
			throw new RuntimeException( 'Invalid Kaspa extended public key prefix.' );
		}

		$decoded = self::base58_decode( $kpub );
		if ( 82 !== strlen( $decoded ) ) {
			throw new RuntimeException( 'Invalid Kaspa extended public key length.' );
		}

		$payload  = substr( $decoded, 0, 78 );
		$checksum = substr( $decoded, 78, 4 );
		$expected = substr( hash( 'sha256', hash( 'sha256', $payload, true ), true ), 0, 4 );
		if ( ! hash_equals( $expected, $checksum ) ) {
			throw new RuntimeException( 'Invalid Kaspa extended public key checksum.' );
		}
		if ( ! hash_equals( self::KPUB_VERSION, substr( $payload, 0, 4 ) ) ) {
			throw new RuntimeException( 'The extended key is not a mainnet kpub.' );
		}

		$depth      = ord( $payload[4] );
		$public_key = substr( $payload, 45, 33 );
		if ( 3 !== $depth ) {
			throw new RuntimeException( 'Expected an account-level kpub at depth 3.' );
		}
		if ( "\x02" !== $public_key[0] && "\x03" !== $public_key[0] ) {
			throw new RuntimeException( 'Invalid compressed public key.' );
		}

		return array(
			'chain_code' => substr( $payload, 13, 32 ),
			'public_key' => $public_key,
		);
	}

	/**
	 * Decode Base58 text while preserving leading zero bytes.
	 *
	 * @param string $input Base58 text.
	 * @return string Decoded bytes.
	 * @throws RuntimeException If the input contains an invalid character.
	 */
	private static function base58_decode( $input ) {
		$alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
		$bytes    = array( 0 );

		foreach ( str_split( $input ) as $character ) {
			$value = strpos( $alphabet, $character );
			if ( false === $value ) {
				throw new RuntimeException( 'Invalid Base58 character.' );
			}

			$carry = $value;
			for ( $i = count( $bytes ) - 1; $i >= 0; --$i ) {
				$carry      += $bytes[ $i ] * 58;
				$bytes[ $i ] = $carry & 0xff;
				$carry       = intdiv( $carry, 256 );
			}
			while ( $carry > 0 ) {
				array_unshift( $bytes, $carry & 0xff );
				$carry = intdiv( $carry, 256 );
			}
		}

		$leading_zeroes = strspn( $input, '1' );
		$byte_count     = count( $bytes );
		while ( $byte_count > 1 && 0 === $bytes[0] ) {
			array_shift( $bytes );
			$byte_count = count( $bytes );
		}
		for ( $i = 0; $i < $leading_zeroes; ++$i ) {
			array_unshift( $bytes, 0 );
		}

		return pack( 'C*', ...$bytes );
	}

	/**
	 * Derive the public key and chain code at the requested child index.
	 *
	 * @param string $compressed_key Compressed parent public key.
	 * @param string $chain_code     Parent chain code.
	 * @param int    $index          Child index.
	 * @return string[] Binary child public key and chain code.
	 * @throws RuntimeException If the child scalar or public key is invalid.
	 */
	private static function derive_public_child( $compressed_key, $chain_code, $index ) {
		$data   = $compressed_key . pack( 'N', $index );
		$digest = hash_hmac( 'sha512', $data, $chain_code, true );
		$scalar = self::bytes_to_decimal( substr( $digest, 0, 32 ) );
		$curve  = self::curve();

		if ( '0' === $scalar || bccomp( $scalar, $curve['n'], 0 ) >= 0 ) {
			throw new RuntimeException( 'Invalid BIP32 child scalar.' );
		}

		$parent       = self::decompress_point( $compressed_key );
		$scalar_point = self::scalar_multiply_generator( substr( $digest, 0, 32 ) );
		$child_point  = self::jacobian_add_mixed( $scalar_point, $parent );
		$child        = self::jacobian_to_affine( $child_point );

		if ( null === $child ) {
			throw new RuntimeException( 'Invalid derived public key.' );
		}

		$prefix = '0' === bcmod( $child['y'], '2', 0 ) ? "\x02" : "\x03";
		return array(
			'public_key' => $prefix . hex2bin( str_pad( self::decimal_to_hex( $child['x'] ), 64, '0', STR_PAD_LEFT ) ),
			'chain_code' => substr( $digest, 32, 32 ),
		);
	}

	/**
	 * Get the secp256k1 parameters used for address derivation.
	 *
	 * @return string[] Field prime, group order and generator coordinates.
	 */
	private static function curve() {
		if ( null === self::$curve ) {
			self::$curve = array(
				'p'  => self::hex_to_decimal( 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F' ),
				'n'  => self::hex_to_decimal( 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141' ),
				'gx' => self::hex_to_decimal( '79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798' ),
				'gy' => self::hex_to_decimal( '483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8' ),
			);
		}
		return self::$curve;
	}

	/**
	 * Read the affine coordinates of a compressed public key.
	 *
	 * @param string $compressed_key Compressed public key bytes.
	 * @return string[] Decimal x and y coordinates.
	 */
	private static function decompress_point( $compressed_key ) {
		$curve = self::curve();
		$x     = self::bytes_to_decimal( substr( $compressed_key, 1, 32 ) );
		$alpha = self::mod( bcadd( bcmul( bcmul( $x, $x, 0 ), $x, 0 ), '7', 0 ) );
		$exp   = bcdiv( bcadd( $curve['p'], '1', 0 ), '4', 0 );
		$y     = bcpowmod( $alpha, $exp, $curve['p'], 0 );
		$odd   = "\x03" === $compressed_key[0];

		if ( ( '1' === bcmod( $y, '2', 0 ) ) !== $odd ) {
			$y = bcsub( $curve['p'], $y, 0 );
		}

		return array(
			'x' => $x,
			'y' => $y,
		);
	}

	/**
	 * Multiply the generator by the scalar used for child derivation.
	 *
	 * @param string $scalar_bytes Binary scalar.
	 * @return string[]|null Jacobian coordinates, or null for the point at infinity.
	 */
	private static function scalar_multiply_generator( $scalar_bytes ) {
		$curve  = self::curve();
		$result = null;
		$g      = array(
			'x' => $curve['gx'],
			'y' => $curve['gy'],
		);

		foreach ( str_split( $scalar_bytes ) as $byte ) {
			$value = ord( $byte );
			for ( $bit = 7; $bit >= 0; --$bit ) {
				$result = self::jacobian_double( $result );
				if ( $value & ( 1 << $bit ) ) {
					$result = self::jacobian_add_mixed( $result, $g );
				}
			}
		}

		return $result;
	}

	/**
	 * Double a point in Jacobian coordinates.
	 *
	 * @param string[]|null $point Jacobian coordinates, or null for infinity.
	 * @return string[]|null Doubled point, or null for infinity.
	 */
	private static function jacobian_double( $point ) {
		if ( null === $point || '0' === $point['y'] ) {
			return null;
		}

		$yy   = self::mod_mul( $point['y'], $point['y'] );
		$yyyy = self::mod_mul( $yy, $yy );
		$s    = self::mod_mul( '4', self::mod_mul( $point['x'], $yy ) );
		$m    = self::mod_mul( '3', self::mod_mul( $point['x'], $point['x'] ) );
		$x3   = self::mod_sub( self::mod_mul( $m, $m ), self::mod_mul( '2', $s ) );
		$y3   = self::mod_sub( self::mod_mul( $m, self::mod_sub( $s, $x3 ) ), self::mod_mul( '8', $yyyy ) );
		$z3   = self::mod_mul( '2', self::mod_mul( $point['y'], $point['z'] ) );

		return array(
			'x' => $x3,
			'y' => $y3,
			'z' => $z3,
		);
	}

	/**
	 * Add an affine point to a point in Jacobian coordinates.
	 *
	 * @param string[]|null $point  Jacobian coordinates, or null for infinity.
	 * @param string[]      $affine Affine coordinates.
	 * @return string[]|null Sum in Jacobian coordinates, or null for infinity.
	 */
	private static function jacobian_add_mixed( $point, $affine ) {
		if ( null === $point ) {
			return array(
				'x' => $affine['x'],
				'y' => $affine['y'],
				'z' => '1',
			);
		}

		$z1z1 = self::mod_mul( $point['z'], $point['z'] );
		$u2   = self::mod_mul( $affine['x'], $z1z1 );
		$s2   = self::mod_mul( $affine['y'], self::mod_mul( $point['z'], $z1z1 ) );
		$h    = self::mod_sub( $u2, $point['x'] );
		$r    = self::mod_sub( $s2, $point['y'] );

		if ( '0' === $h ) {
			return '0' === $r ? self::jacobian_double( $point ) : null;
		}

		$hh  = self::mod_mul( $h, $h );
		$hhh = self::mod_mul( $h, $hh );
		$v   = self::mod_mul( $point['x'], $hh );
		$x3  = self::mod_sub( self::mod_sub( self::mod_mul( $r, $r ), $hhh ), self::mod_mul( '2', $v ) );
		$y3  = self::mod_sub( self::mod_mul( $r, self::mod_sub( $v, $x3 ) ), self::mod_mul( $point['y'], $hhh ) );
		$z3  = self::mod_mul( $point['z'], $h );

		return array(
			'x' => $x3,
			'y' => $y3,
			'z' => $z3,
		);
	}

	/**
	 * Convert Jacobian coordinates to affine coordinates.
	 *
	 * @param string[]|null $point Jacobian coordinates, or null for infinity.
	 * @return string[]|null Affine coordinates, or null for infinity.
	 */
	private static function jacobian_to_affine( $point ) {
		if ( null === $point || '0' === $point['z'] ) {
			return null;
		}

		$curve = self::curve();
		$zinv  = bcpowmod( $point['z'], bcsub( $curve['p'], '2', 0 ), $curve['p'], 0 );
		$zinv2 = self::mod_mul( $zinv, $zinv );
		return array(
			'x' => self::mod_mul( $point['x'], $zinv2 ),
			'y' => self::mod_mul( $point['y'], self::mod_mul( $zinv2, $zinv ) ),
		);
	}

	/**
	 * Reduce an integer modulo the field prime.
	 *
	 * @param string $number Decimal integer.
	 * @return string Nonnegative decimal remainder.
	 */
	private static function mod( $number ) {
		$p      = self::curve()['p'];
		$result = bcmod( $number, $p, 0 );
		return isset( $result[0] ) && '-' === $result[0] ? bcadd( $result, $p, 0 ) : $result;
	}

	/**
	 * Multiply two field elements.
	 *
	 * @param string $left  First factor in decimal notation.
	 * @param string $right Second factor in decimal notation.
	 * @return string Product modulo the field prime.
	 */
	private static function mod_mul( $left, $right ) {
		return self::mod( bcmul( $left, $right, 0 ) );
	}

	/**
	 * Subtract two field elements.
	 *
	 * @param string $left  Minuend in decimal notation.
	 * @param string $right Subtrahend in decimal notation.
	 * @return string Difference modulo the field prime.
	 */
	private static function mod_sub( $left, $right ) {
		return self::mod( bcsub( $left, $right, 0 ) );
	}

	/**
	 * Read an unsigned integer from big-endian bytes.
	 *
	 * @param string $bytes Binary input.
	 * @return string Decimal integer.
	 */
	private static function bytes_to_decimal( $bytes ) {
		return self::hex_to_decimal( bin2hex( $bytes ) );
	}

	/**
	 * Convert a hexadecimal integer to decimal notation.
	 *
	 * @param string $hex Hexadecimal digits.
	 * @return string Decimal integer.
	 */
	private static function hex_to_decimal( $hex ) {
		$result = '0';
		foreach ( str_split( strtolower( $hex ) ) as $digit ) {
			$result = bcadd( bcmul( $result, '16', 0 ), (string) hexdec( $digit ), 0 );
		}
		return $result;
	}

	/**
	 * Convert a nonnegative decimal integer to hexadecimal notation.
	 *
	 * @param string $decimal Decimal integer.
	 * @return string Lowercase hexadecimal digits.
	 */
	private static function decimal_to_hex( $decimal ) {
		if ( '0' === $decimal ) {
			return '0';
		}
		$hex = '';
		while ( bccomp( $decimal, '0', 0 ) > 0 ) {
			$hex     = dechex( (int) bcmod( $decimal, '16', 0 ) ) . $hex;
			$decimal = bcdiv( $decimal, '16', 0 );
		}
		return $hex;
	}

	/**
	 * Encode an address with its network prefix and checksum.
	 *
	 * @param string $payload Binary address payload.
	 * @param string $prefix  Network prefix.
	 * @param int    $version Address version byte.
	 * @return string Encoded address.
	 */
	private static function encode_address( $payload, $prefix, $version ) {
		$five_bit_payload = self::convert_8_to_5( chr( $version ) . $payload );
		$prefix_values    = array_map(
			static function ( $character ) {
				return ord( $character ) & 31;
			},
			str_split( $prefix )
		);
		$checksum_values  = array_merge( $prefix_values, array( 0 ), $five_bit_payload, array_fill( 0, 8, 0 ) );
		$checksum         = self::polymod( $checksum_values );

		for ( $shift = 35; $shift >= 0; $shift -= 5 ) {
			$five_bit_payload[] = ( $checksum >> $shift ) & 31;
		}

		$encoded = '';
		foreach ( $five_bit_payload as $value ) {
			$encoded .= self::CHARSET[ $value ];
		}

		return $prefix . ':' . $encoded;
	}

	/**
	 * Group the address bytes into five-bit values, padding the final group.
	 *
	 * @param string $payload Binary input.
	 * @return int[] Values used to index the address alphabet.
	 */
	private static function convert_8_to_5( $payload ) {
		$output = array();
		$buffer = 0;
		$bits   = 0;
		foreach ( str_split( $payload ) as $character ) {
			$buffer = ( $buffer << 8 ) | ord( $character );
			$bits  += 8;
			while ( $bits >= 5 ) {
				$bits    -= 5;
				$output[] = ( $buffer >> $bits ) & 31;
				$buffer  &= ( 1 << $bits ) - 1;
			}
		}
		if ( $bits > 0 ) {
			$output[] = ( $buffer << ( 5 - $bits ) ) & 31;
		}
		return $output;
	}

	/**
	 * Compute the address checksum.
	 *
	 * @param int[] $values Prefix and payload values with checksum padding.
	 * @return int Checksum value.
	 */
	private static function polymod( $values ) {
		$checksum  = 1;
		$generator = array( 0x98f2bc8e61, 0x79b76d99e2, 0xf33e5fb3c4, 0xae2eabe2a8, 0x1e4f43e470 );
		foreach ( $values as $value ) {
			$top      = $checksum >> 35;
			$checksum = ( ( $checksum & 0x07ffffffff ) << 5 ) ^ $value;
			for ( $i = 0; $i < 5; ++$i ) {
				if ( $top & ( 1 << $i ) ) {
					$checksum ^= $generator[ $i ];
				}
			}
		}
		return $checksum ^ 1;
	}
}
