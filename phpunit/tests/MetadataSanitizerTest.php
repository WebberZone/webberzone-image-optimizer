<?php
/**
 * Tests for upload metadata sanitization.
 *
 * @package WebberZone\Image_Optimizer
 */

use WebberZone\Image_Optimizer\Metadata\Sanitizer;

/**
 * Privacy leak and fail-closed coverage for the byte-level sanitizer.
 *
 * @since 1.4.0
 */
class MetadataSanitizerTest extends WP_UnitTestCase
{
	private const SENTINEL = 'WZIO_METADATA_LEAK_SENTINEL';

	/**
	 * Format and mode cases where descriptive metadata must not survive.
	 *
	 * @since 1.4.0
	 *
	 * @return array<int, array{string,string}>
	 */
	public function leak_provider(): array
	{
		return array(
			array( 'jpeg', 'all' ),
			array( 'jpeg-gps', 'location' ),
			array( 'jpeg-trailing', 'location' ),
			array( 'png', 'location' ),
			array( 'webp-alpha', 'all' ),
			array( 'jpeg-photoshop', 'location' ),
			array( 'jpeg-extended', 'location' ),
		);
	}

	/**
	 * Location or full removal strips embedded leak markers.
	 *
	 * @since 1.4.0
	 *
	 * @dataProvider leak_provider
	 */
	public function test_privacy_mode_removes_embedded_markers( string $format, string $mode ): void
	{
		$bytes = $this->bytes_with_marker( $format );
		if ( null === $bytes ) {
			$this->markTestSkipped( 'Could not build a ' . $format . ' fixture on this server.' );
		}

		$file = tempnam( sys_get_temp_dir(), 'wzio-metadata' );
		file_put_contents( $file, $bytes );

		$this->assertTrue( Sanitizer::sanitize_file( $file, $mode ) );
		$this->assertStringNotContainsString( self::SENTINEL, file_get_contents( $file ) );
		if ( 'jpeg-extended' === $format ) {
			$this->assertStringContainsString( 'KEPT_RIGHTS', file_get_contents( $file ) );
		}
		if ( 'webp-alpha' === $format ) {
			$this->assertStringContainsString( 'ALPH', file_get_contents( $file ) );
		}
		wp_delete_file( $file );
	}

	/**
	 * Malformed input returns an error instead of passing bytes through.
	 *
	 * @since 1.4.0
	 */
	public function test_malformed_jpeg_fails_closed(): void
	{
		$broken = "\xff\xd8\xff\xe0\x00\x10JFIF\x00";
		$result = Sanitizer::sanitize( $broken, 'all' );
		$this->assertWPError( $result );
	}

	/**
	 * Build an image with a descriptive metadata marker.
	 *
	 * @since 1.4.0
	 *
	 * @param string $format jpeg, jpeg-gps, jpeg-trailing, jpeg-photoshop, jpeg-extended, png or webp-alpha.
	 * @return string|null
	 */
	private function bytes_with_marker( string $format ): ?string
	{
		$xmp = $this->xmp_with_city( self::SENTINEL );
		if ( 'jpeg-photoshop' === $format ) {
			// IFD0 points to a GPS IFD whose one ASCII value is the marker.
			$tiff = 'MM' . pack( 'nNnnnNNN', 42, 8, 1, 0x8825, 4, 1, 26, 0 ) . pack( 'nnnNNN', 1, 0x1B, 2, strlen( self::SENTINEL ), 44, 0 ) . self::SENTINEL;
			$body = "Photoshop 3.0\0" . '8BIM' . pack( 'nnN', 0x0423, 0, strlen( $tiff ) ) . $tiff . ( strlen( $tiff ) % 2 ? "\0" : '' );

			return $this->jpeg_with_segments( "\xff\xed" . pack( 'n', strlen( $body ) + 2 ) . $body );
		}
		if ( 'jpeg-extended' === $format ) {
			$extended = str_replace( '</rdf:Description>', '<dc:rights xmlns:dc="http://purl.org/dc/elements/1.1/">KEPT_RIGHTS</dc:rights></rdf:Description>', $xmp );
			$body     = "http://ns.adobe.com/xmp/extension/\0" . strtoupper( md5( $extended ) ) . pack( 'NN', strlen( $extended ), 0 ) . $extended;

			return $this->jpeg_with_segments( "\xff\xe1" . pack( 'n', strlen( $body ) + 2 ) . $body );
		}
		if ( 'jpeg-gps' === $format ) {
			$xmp = str_replace( '<photoshop:City>', '<custom:gPsLatitude xmlns:custom="urn:custom" custom:gPsLongitude="' . self::SENTINEL . '">' , $xmp );
			$xmp = str_replace( '</photoshop:City>', '</custom:gPsLatitude>', $xmp );
			return $this->jpeg_with_xmp( $xmp );
		}
		if ( 'jpeg' === $format || 'jpeg-trailing' === $format ) {
			$jpg = $this->jpeg_with_xmp( $xmp );
			if ( null === $jpg ) {
				return null;
			}
			if ( 'jpeg-trailing' === $format ) {
				return $jpg . self::SENTINEL;
			}

			return $jpg;
		}
		if ( 'png' === $format ) {
			return $this->png_with_xmp_itxt( $xmp );
		}
		if ( 'webp-alpha' === $format ) {
			return $this->webp_with_xmp( $xmp, true );
		}

		return null;
	}

	/**
	 * Build an XMP packet.
	 *
	 * @since 1.4.0
	 *
	 * @param string $city City value to leak.
	 * @return string
	 */
	private function xmp_with_city( string $city ): string
	{
		return '<?xpacket begin="" id="W"?>'
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/">'
			. '<photoshop:City>' . htmlspecialchars( $city, ENT_XML1 ) . '</photoshop:City>'
			. '</rdf:Description></rdf:RDF></x:xmpmeta>';
	}

	/**
	 * Build an image containing XMP.
	 *
	 * @since 1.4.0
	 *
	 * @param string $xmp XMP packet.
	 * @return string|null
	 */
	private function jpeg_with_xmp( string $xmp ): ?string
	{
		$body = "http://ns.adobe.com/xap/1.0/\0" . $xmp;

		return $this->jpeg_with_segments( "\xff\xe1" . pack( 'n', strlen( $body ) + 2 ) . $body );
	}

	/**
	 * Build a JPEG with extra segments after SOI.
	 *
	 * @since 1.4.0
	 *
	 * @param string $segments Raw APP segments.
	 * @return string|null
	 */
	private function jpeg_with_segments( string $segments ): ?string
	{
		if ( ! function_exists( 'imagejpeg' ) ) {
			return null;
		}

		$image = imagecreatetruecolor( 2, 2 );
		if ( false === $image ) {
			return null;
		}

		ob_start();
		imagejpeg( $image );
		$jpg = ob_get_clean();
		imagedestroy( $image );

		if ( ! is_string( $jpg ) || "\xff\xd8" !== substr( $jpg, 0, 2 ) ) {
			return null;
		}

		return substr( $jpg, 0, 2 ) . $segments . substr( $jpg, 2 );
	}

	/**
	 * Build an image containing XMP.
	 *
	 * @since 1.4.0
	 *
	 * @param string $xmp XMP packet.
	 * @return string|null
	 */
	private function png_with_xmp_itxt( string $xmp ): ?string
	{
		if ( ! function_exists( 'imagepng' ) ) {
			return null;
		}

		$image = imagecreatetruecolor( 2, 2 );
		if ( false === $image ) {
			return null;
		}

		ob_start();
		imagepng( $image );
		$png = ob_get_clean();
		imagedestroy( $image );

		if ( ! is_string( $png ) || "\x89PNG\r\n\x1a\n" !== substr( $png, 0, 8 ) ) {
			return null;
		}

		$chunk = 'XML:com.adobe.xmp' . "\0\0\0\0\0" . $xmp;
		$insert = pack( 'N', strlen( $chunk ) ) . 'iTXt' . $chunk . pack( 'N', crc32( 'iTXt' . $chunk ) & 0xffffffff );

		$pos = strpos( $png, 'IDAT' );
		if ( false === $pos ) {
			return null;
		}

		return substr( $png, 0, $pos - 4 ) . $insert . substr( $png, $pos - 4 );
	}

	/**
	 * Build an image containing XMP.
	 *
	 * @since 1.4.0
	 *
	 * @param string $xmp        XMP packet.
	 * @param bool   $with_alpha Whether to include an ALPH chunk.
	 * @return string|null
	 */
	private function webp_with_xmp( string $xmp, bool $with_alpha ): ?string
	{
		if ( ! class_exists( 'Imagick' ) ) {
			return null;
		}

		$imagick = new Imagick();
		$imagick->newImage( 2, 2, $with_alpha ? 'transparent' : 'white' );
		if ( $with_alpha ) {
			$imagick->setImageAlphaChannel( Imagick::ALPHACHANNEL_ACTIVATE );
		}
		$imagick->setImageFormat( 'webp' );
		$bytes = $imagick->getImageBlob();
		$imagick->clear();

		if ( ! is_string( $bytes ) || 'RIFF' !== substr( $bytes, 0, 4 ) ) {
			return null;
		}

		if ( false === strpos( $bytes, self::SENTINEL ) ) {
			$xmp_chunk = 'XMP ' . pack( 'V', strlen( $xmp ) ) . $xmp;
			$pad       = strlen( $xmp ) % 2 ? "\0" : '';
			$insert    = $xmp_chunk . $pad;
			$bytes     = substr( $bytes, 0, 12 ) . $insert . substr( $bytes, 12 );
			$size      = strlen( $bytes ) - 8;
			$bytes     = substr_replace( $bytes, pack( 'V', $size ), 4, 4 );
		}

		return $bytes;
	}
}