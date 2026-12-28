<?php
/**
 * XMP metadata helpers for metadata sanitization.
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Metadata;

if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * Removes location fields from XMP packets.
 *
 * @since 1.4.0
 */
class Sanitizer_Xmp {

	/**
	 * Location property names by namespace.
	 *
	 * @since 1.4.0
	 * @var array<string, string[]>
	 */
	private const LOCATION_PROPERTIES = array(
		'http://ns.adobe.com/exif/1.0/'               => array(),
		'http://ns.adobe.com/photoshop/1.0/'          => array( 'City', 'State', 'Country' ),
		'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/' => array( 'Location', 'CountryCode' ),
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/' => array( 'LocationCreated', 'LocationShown' ),
		'http://www.dji.com/drone-dji/1.0/'           => array(),
	);

	/**
	 * Strip location properties from an XMP packet.
	 *
	 * @since 1.4.0
	 *
	 * @param string $xmp Raw XMP string, with or without packet wrapper.
	 * @return string|\WP_Error
	 */
	public static function strip_location( string $xmp ) {
		$xmp = rtrim( $xmp, "\0" );
		if ( '' === $xmp ) {
			return Sanitizer::verification_error( 'wzio_metadata_xmp' );
		}

		$inner = preg_replace( '/<\?xml\s[^?]*\?>\s*/i', '', $xmp, 1 );
		if ( ! is_string( $inner ) || '' === $inner ) {
			$inner = $xmp;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$wrapped  = '<root>' . $inner . '</root>';
		$loaded   = $document->loadXML(
			$wrapped,
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return Sanitizer::verification_error( 'wzio_metadata_xmp' );
		}

		$root = $document->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( ! $root ) {
			return Sanitizer::verification_error( 'wzio_metadata_xmp' );
		}

		foreach ( $root->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( XML_DOCUMENT_TYPE_NODE === $child->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				return Sanitizer::verification_error( 'wzio_metadata_xmp' );
			}
		}

		$xpath   = new \DOMXPath( $document );
		$gps     = '*[starts-with(translate(local-name(), "gps", "GPS"), "GPS")]';
		$queries = array( '//' . $gps, '//@' . $gps );
		foreach ( self::LOCATION_PROPERTIES as $ns => $properties ) {
			if ( ! $properties ) {
				continue;
			}
			$prefix = 'location' . count( $queries );
			$xpath->registerNamespace( $prefix, $ns );
			foreach ( $properties as $property ) {
				$queries[] = '//' . $prefix . ':' . $property;
				$queries[] = '//@' . $prefix . ':' . $property;
			}
		}

		foreach ( $queries as $query ) {
			$nodes = $xpath->query( $query );
			if ( false === $nodes ) {
				return Sanitizer::verification_error( 'wzio_metadata_xmp' );
			}

			foreach ( $nodes as $node ) {
				// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( $node instanceof \DOMAttr ) {
					$node->ownerElement->removeAttributeNode( $node );
				} elseif ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
				// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		}

		$output = '';
		foreach ( $root->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$output .= $document->saveXML( $child );
		}

		if ( '' === $output ) {
			return Sanitizer::verification_error( 'wzio_metadata_xmp' );
		}

		return $output;
	}

	/**
	 * Whether an assembled extended XMP packet may contain location fields.
	 *
	 * @since 1.4.0
	 *
	 * @param string $xmp Assembled XML bytes.
	 * @return bool
	 */
	public static function extension_has_location( string $xmp ): bool {
		foreach ( array_keys( self::LOCATION_PROPERTIES ) as $ns ) {
			if ( false !== strpos( $xmp, $ns ) ) {
				return true;
			}
		}

		return false !== stripos( $xmp, 'GPS' );
	}
}
