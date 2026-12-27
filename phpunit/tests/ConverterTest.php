<?php
/**
 * Tests for the conversion pipeline.
 *
 * @package WebberZone\Image_Optimizer
 */

use WebberZone\Image_Optimizer\Attachment_Meta;
use WebberZone\Image_Optimizer\Capabilities;
use WebberZone\Image_Optimizer\Converter;
use WebberZone\Image_Optimizer\Frontend\Resolver;
use WebberZone\Image_Optimizer\Sidecar_Ownership;
use WebberZone\Image_Optimizer\Util\Helpers;

/**
 * End to end conversion of a real attachment.
 */
class ConverterTest extends WP_UnitTestCase
{

    /**
     * Attachment IDs created by a test.
     *
     * @var array<int, int>
     */
    private $attachments = array();

    /**
     * Set up.
     */
    public function set_up()
    {
        parent::set_up();

        if (! Capabilities::supports('webp') ) {
            // A silent skip here would let CI go green while testing nothing, so
            // say exactly what the server reported and why the probe rejected it.
            $this->markTestSkipped(
                'This server cannot encode WebP. ' . self::describe_capabilities()
            );
        }
    }

    /**
     * Summarise what the encoders reported, for a skip message worth reading.
     *
     * @return string Diagnostic line.
     */
    private static function describe_capabilities()
    {
        $report = Capabilities::get(true);

        $parts = array(
        'imagick_loaded=' . (int) extension_loaded('imagick'),
        'gd_loaded=' . (int) extension_loaded('gd'),
        'imagewebp=' . (int) function_exists('imagewebp'),
        'imageavif=' . (int) function_exists('imageavif'),
        'report=' . wp_json_encode($report['drivers']),
        self::describe_probe(),
        );

        if (class_exists('\Imagick') ) {
            try {
                $formats = array_intersect(array( 'WEBP', 'AVIF' ), array_map('strtoupper', \Imagick::queryFormats()));
                $parts[] = 'imagick_delegates=' . implode('/', $formats);
            } catch ( \Throwable $e ) {
                $parts[] = 'imagick_delegates=error:' . $e->getMessage();
            }
        }

        return implode(' ', $parts);
    }

	/**
	 * Re-run the probe by hand and report what each driver actually said.
	 *
	 * @return string Diagnostic line.
	 */
	private static function describe_probe() {
		$binary = base64_decode( \WebberZone\Image_Optimizer\Capabilities::PROBE_IMAGE, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $binary ) {
			return 'probe=base64_decode_failed';
		}

		$path = wp_tempnam( 'wzio-diag.png' );

		if ( ! $path ) {
			return 'probe=tempnam_failed';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = file_put_contents( $path, $binary );

		clearstatcache( true, $path );

		$size  = wp_getimagesize( $path );
		$parts = array(
			'probe_bytes=' . strlen( $binary ),
			'probe_written=' . var_export( $written, true ),
			'probe_dims=' . ( is_array( $size ) ? $size[0] . 'x' . $size[1] : 'unreadable' ),
		);

		$drivers = array(
			new \WebberZone\Image_Optimizer\Drivers\Imagick_Driver(),
			new \WebberZone\Image_Optimizer\Drivers\GD_Driver(),
		);

		foreach ( $drivers as $driver ) {
			$name = $driver::get_name();

			if ( ! $driver::is_available() ) {
				$parts[] = $name . '=unavailable';
				continue;
			}

			$target = $path . '.webp';
			$result = $driver->convert( $path, $target, 'webp', array( 'quality' => 70 ) );

			$parts[] = $name . '=' . ( true === $result ? 'ok' : $result->get_error_code() . ':' . $result->get_error_message() );

			if ( file_exists( $target ) ) {
				wp_delete_file( $target );
			}
		}

		wp_delete_file( $path );

		return implode( ' ', $parts );
	}

    /**
     * Tear down.
     */
    public function tear_down()
    {
        foreach ( $this->attachments as $id ) {
            Converter::delete_sidecars($id);
            wp_delete_attachment($id, true);
        }

        $this->attachments = array();

        wzio_update_option('sidecar_naming', 'append');

        parent::tear_down();
    }

    /**
     * Create a photographic JPEG that WebP can compress well.
     *
     * A flat colour block would compress to almost nothing in both formats and
     * would tell us nothing about whether the encoder actually ran.
     *
     * @param  int $width  Image width.
     * @param  int $height Image height.
     * @return int Attachment ID.
     */
    private function create_attachment( $width = 400, $height = 300 )
    {
        $image = imagecreatetruecolor($width, $height);

        for ( $x = 0; $x < $width; $x++ ) {
            for ( $y = 0; $y < $height; $y++ ) {
                imagesetpixel(
                    $image,
                    $x,
                    $y,
                    imagecolorallocate(
                        $image,
                        ( $x * 7 ) % 256,
                        ( $y * 5 ) % 256,
                        ( ( $x + $y ) * 3 ) % 256
                    )
                );
            }
        }

        $uploads = wp_upload_dir();
        $file    = $uploads['path'] . '/wzio-test-' . wp_generate_password(8, false) . '.jpg';

        wp_mkdir_p($uploads['path']);
        imagejpeg($image, $file, 92);
        imagedestroy($image);

        $attachment_id = $this->factory->attachment->create_object(
            $file,
            0,
            array(
            'post_mime_type' => 'image/jpeg',
            'post_title'     => 'WZIO test image',
            )
        );

        wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $file));

        $this->attachments[] = $attachment_id;

        return $attachment_id;
    }

    /**
     * Conversion writes a sidecar next to the source and leaves it in place.
     */
    public function test_conversion_writes_a_smaller_sidecar()
    {
        $id     = $this->create_attachment();
        $source = get_attached_file($id);

        $summary = Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        $this->assertNotWPError($summary);
        $this->assertGreaterThan(0, $summary['converted']);

        $sidecar = Helpers::sidecar_path($source, 'webp');

        $this->assertFileExists($sidecar);
        $this->assertLessThan(filesize($source), filesize($sidecar));
    }

    /**
     * The original file is never modified.
     */
    public function test_the_original_is_untouched()
    {
        $id     = $this->create_attachment();
        $source = get_attached_file($id);
        $before = md5_file($source);

        Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        $this->assertSame($before, md5_file($source));
    }

    /**
     * Totals reflect a real saving against the source bytes.
     */
    public function test_totals_report_a_saving()
    {
        $id = $this->create_attachment();

        Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        $totals = Attachment_Meta::get_totals($id);

        $this->assertGreaterThan(0, $totals['files']);
        $this->assertGreaterThan(0, $totals['saved']);
        $this->assertLessThan($totals['source'], $totals['converted']);
    }

    /**
     * Re-running without force reuses the existing sidecar.
     */
    public function test_an_existing_sidecar_is_reused()
    {
        $id      = $this->create_attachment();
        $source  = get_attached_file($id);
        $sidecar = Helpers::sidecar_path($source, 'webp');

        Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        $this->assertFileExists($sidecar);

        // Age the source, then stamp the sidecar in between: it is newer than
        // its source, so it is current and must be left alone.
        $now = time();
        touch($source, $now - 120);
        touch($sidecar, $now - 60);
        clearstatcache();

        Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        clearstatcache();

        $this->assertSame($now - 60, filemtime($sidecar));
    }

    public function test_naming_cleanup_rechecks_the_written_file_and_invalidates_the_old_url()
    {
        wzio_update_option('sidecar_naming', 'append');
        $id = $this->create_attachment();
        $source = get_attached_file($id);
        $sidecar = Helpers::sidecar_path($source, 'webp');
        $this->assertNotWPError(Converter::convert_attachment($id, array('formats' => array('webp'), 'force' => true)));
        $this->assertFileExists($sidecar);
        $bytes = file_get_contents($sidecar);
        $url = wp_get_attachment_url($id);
        $this->assertNotEmpty(Resolver::resolve($url, 'webp'));

        wzio_update_option('sidecar_naming', 'replace');
        $preview = Sidecar_Ownership::preview(array($id));
        $this->assertArrayHasKey(_wp_relative_upload_path($sidecar), $preview);
        $this->assertFileExists($sidecar);

        $changed = $bytes;
        $changed[strlen($changed) - 1] = chr(ord($changed[strlen($changed) - 1]) ^ 1);
        file_put_contents($sidecar, $changed);
        $this->assertSame(count($preview) - 1, Sidecar_Ownership::remove($preview));
        $this->assertSame($changed, file_get_contents($sidecar));

        file_put_contents($sidecar, $bytes);
        $this->assertSame(1, Sidecar_Ownership::remove($preview));
        $this->assertFileDoesNotExist($sidecar);
        $this->assertFileExists($source);

        wzio_update_option('sidecar_naming', 'append');
        $this->assertSame('', Resolver::resolve($url, 'webp'));
    }

    /**
     * Replace naming must not adopt or overwrite an unrelated upload.
     */
    public function test_an_unrelated_image_at_the_sidecar_path_is_left_alone()
    {
        wzio_update_option('sidecar_naming', 'replace');

        $id     = $this->create_attachment();
        $source = get_attached_file($id);
        $path   = Helpers::sidecar_path($source, 'webp');

        // Stands in for a WebP uploaded separately that happens to share the name.
        $image = imagecreatetruecolor(64, 64);
        imagewebp($image, $path, 80);
        imagedestroy($image);

        $before = filesize($path);
        clearstatcache();

        Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        clearstatcache();

        $this->assertFileExists($path);
        $this->assertSame($before, filesize($path));

        $size = wp_getimagesize($path);

        $this->assertSame(64, $size[0]);

        $record = Attachment_Meta::get($id);

        $this->assertSame('occupied', $record['files'][ wp_basename($source) ]['webp']['skip']);
    }

    /**
     * A copy that is not smaller than its source is discarded, not kept.
     */
    public function test_a_larger_result_is_discarded_and_remembered()
    {
        $id = $this->create_attachment();

        // Demanding a 99% saving guarantees every result is rejected.
        Converter::convert_attachment(
            $id,
            array(
            'formats'    => array( 'webp' ),
            'min_saving' => 99,
            'force'      => true,
            )
        );

        $sidecar = Helpers::sidecar_path(get_attached_file($id), 'webp');

        $this->assertFileDoesNotExist($sidecar);

        $record = Attachment_Meta::get_file($id, wp_basename((string) get_attached_file($id)));

        $this->assertSame('larger', $record['webp']['skip']);
        $this->assertFalse(Attachment_Meta::is_converted($record, 'webp'));
    }

    /**
     * A rejected encode leaves a usable sidecar from elsewhere in place.
     */
    public function test_a_usable_sidecar_survives_a_rejected_encode()
    {
        $id      = $this->create_attachment();
        $source  = get_attached_file($id);
        $sidecar = Helpers::sidecar_path($source, 'webp');

        // Stands in for a sidecar another optimizer left behind.
        file_put_contents($sidecar, str_repeat('x', 32));

        Converter::convert_attachment(
            $id,
            array(
            'formats'    => array( 'webp' ),
            'min_saving' => 99,
            'force'      => true,
            )
        );

        clearstatcache();

        $this->assertFileExists($sidecar);
        $this->assertSame(32, filesize($sidecar));

        $record = Attachment_Meta::get_file($id, wp_basename((string) $source));

        $this->assertTrue(Attachment_Meta::is_converted($record, 'webp'));
        $this->assertSame(32, $record['webp']['bytes']);
    }

    /**
     * Deleting the copies removes the files and the record, not the original.
     */
    public function test_deleting_the_copies_leaves_the_original()
    {
        $id     = $this->create_attachment();
        $source = get_attached_file($id);

        Converter::convert_attachment($id, array( 'formats' => array( 'webp' ) ));

        $this->assertGreaterThan(0, Converter::delete_sidecars($id));

        $this->assertFileDoesNotExist(Helpers::sidecar_path($source, 'webp'));
        $this->assertFileExists($source);
        $this->assertEmpty(Attachment_Meta::get($id)['files']);

        wzio_update_option('sidecar_naming', 'replace');

        $uploads = wp_upload_dir();
        $shared  = $uploads['path'] . '/shared-' . wp_generate_password(6, false);
        $webp    = $shared . '.webp';
        $jpg     = $shared . '.jpg';

        $image = imagecreatetruecolor(64, 64);
        imagewebp($image, $webp, 80);
        imagejpeg($image, $jpg, 90);
        imagedestroy($image);

        $webp_hash = md5_file($webp);

        $this->create_webp_attachment($webp);

        $jpg_id = $this->factory->attachment->create_object(
            $jpg,
            0,
            array(
            'post_mime_type' => 'image/jpeg',
            'post_title'     => 'Shared jpeg',
            )
        );
        wp_update_attachment_metadata($jpg_id, wp_generate_attachment_metadata($jpg_id, $jpg));
        $this->attachments[] = $jpg_id;

        Converter::convert_attachment($jpg_id, array( 'formats' => array( 'webp' ) ));

        $record = Attachment_Meta::get_file($jpg_id, wp_basename($jpg));

        $this->assertSame($webp_hash, md5_file($webp));
        $this->assertFalse(Attachment_Meta::is_converted($record, 'webp'));
        $this->assertSame('occupied', $record['webp']['skip']);

        Converter::delete_sidecars($jpg_id);

        $this->assertFileExists($webp);

        $adopted_id = $this->create_attachment();
        $adopted    = Helpers::sidecar_path((string) get_attached_file($adopted_id), 'webp');

        file_put_contents($adopted, str_repeat('x', 32));

        Converter::convert_attachment(
            $adopted_id,
            array(
            'formats'    => array( 'webp' ),
            'min_saving' => 99,
            'force'      => true,
            )
        );

        clearstatcache();

        $record = Attachment_Meta::get_file($adopted_id, wp_basename((string) get_attached_file($adopted_id)));

        $this->assertSame(32, filesize($adopted));
        $this->assertTrue(Attachment_Meta::is_converted($record, 'webp'));

        Converter::delete_sidecars($adopted_id);

        $this->assertFileDoesNotExist($adopted);

        $sized_id = $this->create_attachment();
        $sized    = wp_get_attachment_metadata($sized_id);
        $thumb    = $sized['sizes']['thumbnail']['file'];
        $thumb_wp = dirname((string) get_attached_file($sized_id)) . '/' . preg_replace('/\.jpg$/', '.webp', $thumb);

        $image = imagecreatetruecolor(150, 150);
        imagewebp($image, $thumb_wp, 80);
        imagedestroy($image);

        $thumb_hash = md5_file($thumb_wp);

        $this->create_webp_attachment(
            $uploads['path'] . '/owner-' . wp_generate_password(6, false) . '.webp',
            array( 'thumbnail' => array( 'file' => wp_basename($thumb_wp), 'width' => 150, 'height' => 150 ) )
        );

        Converter::convert_attachment($sized_id, array( 'formats' => array( 'webp' ) ));

        $record = Attachment_Meta::get_file($sized_id, $thumb);

        $this->assertSame($thumb_hash, md5_file($thumb_wp));
        $this->assertSame('occupied', $record['webp']['skip']);

        Converter::delete_sidecars($sized_id);

        $this->assertFileExists($thumb_wp);
    }

    /**
     * Create an attachment for a WebP file another user uploaded.
     *
     * @param  string               $file  Absolute path.
     * @param  array<string, mixed> $sizes Sub-sizes to list in the metadata.
     * @return int Attachment ID.
     */
    private function create_webp_attachment( $file, array $sizes = array() )
    {
        $attachment_id = $this->factory->attachment->create_object(
            $file,
            0,
            array(
            'post_mime_type' => 'image/webp',
            'post_title'     => 'Foreign webp',
            )
        );

        update_post_meta($attachment_id, '_wp_attached_file', _wp_relative_upload_path($file));
        update_post_meta(
            $attachment_id,
            '_wp_attachment_metadata',
            array(
            'file'   => _wp_relative_upload_path($file),
            'width'  => 64,
            'height' => 64,
            'sizes'  => $sizes,
            )
        );

        $this->attachments[] = $attachment_id;

        return $attachment_id;
    }

    /**
     * Only image types the plugin understands are accepted.
     */
    public function test_only_supported_images_are_convertible()
    {
        $id = $this->create_attachment();

        $this->assertTrue(Converter::is_convertible_attachment($id));
        $webp = self::factory()->attachment->create(array( 'post_mime_type' => 'image/webp' ));
        $this->assertFalse(Converter::is_convertible_attachment($webp, array( 'webp' )));
        $this->assertTrue(Converter::is_convertible_attachment($webp, array( 'avif' )));
        $this->assertFalse(Converter::is_convertible_attachment(0));
        $this->assertFalse(Converter::is_convertible_attachment(self::factory()->post->create()));
    }

    /**
     * An excluded path is skipped even though it is otherwise convertible.
     */
    public function test_excluded_paths_are_skipped()
    {
        $id = $this->create_attachment();

        $this->assertNotEmpty(Converter::get_attachment_files($id));

        // The stem without the extension, so the sub-size files match too.
        $fragment = pathinfo((string) get_attached_file($id), PATHINFO_FILENAME);

        wzio_update_option('exclude_paths', $fragment);

        $this->assertSame(array(), Converter::get_attachment_files($id));

        wzio_update_option('exclude_paths', '');
    }
}
