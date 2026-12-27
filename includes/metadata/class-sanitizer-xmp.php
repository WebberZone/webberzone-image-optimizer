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
	 * Namespace URIs that may carry location fields.
	 *
	 * @since 1.4.0
	 * @var array<int, string>
	 */
	private const LOCATION_NAMESPACES = array(
		'http://ns.adobe.com/exif/1.0/',
		'http://ns.adobe.com/photoshop/1.0/',
		'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/',
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/',
		'http://www.dji.com/drone-dji/1.0/',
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
			return new \WP_Error( 'wzio_metadata_xmp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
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
			return new \WP_Error( 'wzio_metadata_xmp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		$root = $document->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( ! $root ) {
			return new \WP_Error( 'wzio_metadata_xmp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		foreach ( $root->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( XML_DOCUMENT_TYPE_NODE === $child->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				return new \WP_Error( 'wzio_metadata_xmp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}
		}

		$xpath = new \DOMXPath( $document );
		$xpath->registerNamespace( 'rdf', 'http://www.w3.org/1999/02/22-rdf-syntax-ns#' );
		$xpath->registerNamespace( 'exif', 'http://ns.adobe.com/exif/1.0/' );
		$xpath->registerNamespace( 'photoshop', 'http://ns.adobe.com/photoshop/1.0/' );
		$xpath->registerNamespace( 'ps', 'http://ns.adobe.com/photoshop/1.0/' );
		$xpath->registerNamespace( 'Iptc4xmpCore', 'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/' );
		$xpath->registerNamespace( 'Iptc4xmpExt', 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/' );
		$xpath->registerNamespace( 'xmpNote', 'http://ns.adobe.com/xmp/note/' );
		$xpath->registerNamespace( 'drone-dji', 'http://www.dji.com/drone-dji/1.0/' );

		$queries = array(
			'//*[starts-with(translate(local-name(), "gps", "GPS"), "GPS")]',
			'//@photoshop:City',
			'//@photoshop:State',
			'//@photoshop:Country',
			'//@ps:City',
			'//@ps:State',
			'//@ps:Country',
			'//photoshop:City',
			'//photoshop:State',
			'//photoshop:Country',
			'//ps:City',
			'//ps:State',
			'//ps:Country',
			'//Iptc4xmpCore:Location',
			'//Iptc4xmpCore:CountryCode',
			'//@Iptc4xmpCore:Location',
			'//@Iptc4xmpCore:CountryCode',
			'//Iptc4xmpExt:LocationCreated',
			'//Iptc4xmpExt:LocationShown',
			'//@Iptc4xmpExt:LocationCreated',
			'//@Iptc4xmpExt:LocationShown',
			'//xmpNote:HasExtendedXMP',
			'//@xmpNote:HasExtendedXMP',
		);

		foreach ( $queries as $query ) {
			$nodes = $xpath->query( $query );
			if ( false === $nodes ) {
				return new \WP_Error( 'wzio_metadata_xmp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
			}

			foreach ( $nodes as $node ) {
				if ( $node instanceof \DOMAttr ) {
					$node->ownerElement->removeAttributeNode( $node ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					continue;
				}
				$parent = $node->parentNode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( $parent ) {
					$parent->removeChild( $node );
				}
			}
		}

		self::strip_location_attributes( $root );

		$output = '';
		foreach ( $root->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$output .= $document->saveXML( $child );
		}

		if ( '' === $output ) {
			return new \WP_Error( 'wzio_metadata_xmp', __( 'The image was not uploaded because its metadata could not be verified. Re-save it in an image editor or choose Keep metadata in the Original image metadata setting.', 'webberzone-image-optimizer' ) );
		}

		return $output;
	}

	/**
	 * Return true when the string contains an XMP packet declaration.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload XMP or wrapper bytes.
	 * @return bool
	 */
	public static function looks_like_xmp( string $payload ): bool {
		return false !== strpos( $payload, '<?xpacket' ) || false !== strpos( $payload, 'xmpmeta' );
	}

	/**
	 * Whether a payload is an Adobe extended-XMP segment prefix.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload Segment body without JPEG wrapper.
	 * @return bool
	 */
	public static function is_extension_segment( string $payload ): bool {
		return 0 === strpos( $payload, "http://ns.adobe.com/xmp/extension/\0" );
	}

	/**
	 * Whether extended XMP likely still carries location metadata.
	 *
	 * @since 1.4.0
	 *
	 * @param string $payload Extended segment body.
	 * @return bool
	 */
	public static function extension_has_location( string $payload ): bool {
		if ( ! self::is_extension_segment( $payload ) ) {
			return false;
		}

		$inner = substr( $payload, strlen( "http://ns.adobe.com/xmp/extension/\0" ) );
		foreach ( self::LOCATION_NAMESPACES as $ns ) {
			if ( false !== strpos( $inner, $ns ) ) {
				return true;
			}
		}
		if ( false !== stripos( $inner, 'GPS' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Remove location attributes from every element in a subtree.
	 *
	 * @since 1.4.0
	 *
	 * @param \DOMNode $node Root node.
	 * @return void
	 */
	private static function strip_location_attributes( \DOMNode $node ): void {
		if ( $node instanceof \DOMElement ) {
			$remove = array();
			foreach ( $node->attributes as $attr ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$ns = $attr->namespaceURI ?? '';
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$local = $attr->localName ?? $attr->nodeName;
				if ( self::is_location_attribute( $ns, $local ) ) {
					$remove[] = $attr;
				}
			}
			foreach ( $remove as $attr ) {
				$node->removeAttributeNode( $attr );
			}
		}

		if ( ! $node->hasChildNodes() ) {
			return;
		}

		$children = array();
		foreach ( $node->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$children[] = $child;
		}
		foreach ( $children as $child ) {
			self::strip_location_attributes( $child );
		}
	}

	/**
	 * Whether an attribute name is a location field.
	 *
	 * @since 1.4.0
	 *
	 * @param string $ns_uri Namespace URI.
	 * @param string $local  Local name.
	 * @return bool
	 */
	private static function is_location_attribute( string $ns_uri, string $local ): bool {
		if ( 0 === stripos( $local, 'GPS' ) ) {
			return true;
		}
		if ( 'http://ns.adobe.com/photoshop/1.0/' === $ns_uri && in_array( $local, array( 'City', 'State', 'Country' ), true ) ) {
			return true;
		}
		if ( 'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/' === $ns_uri && in_array( $local, array( 'Location', 'CountryCode' ), true ) ) {
			return true;
		}
		if ( 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/' === $ns_uri && in_array( $local, array( 'LocationCreated', 'LocationShown' ), true ) ) {
			return true;
		}
		if ( 'http://ns.adobe.com/xmp/note/' === $ns_uri && 'HasExtendedXMP' === $local ) {
			return true;
		}

		return false;
	}
}
