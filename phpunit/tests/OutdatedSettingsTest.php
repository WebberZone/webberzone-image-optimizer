<?php
/**
 * Tests for settings fingerprints and outdated selection.
 *
 * @package WebberZone\Image_Optimizer
 */

use WebberZone\Image_Optimizer\Attachment_Meta;
use WebberZone\Image_Optimizer\Converter;
use WebberZone\Image_Optimizer\Scanner;

/**
 * Covers the per-copy fingerprint, the schema migration and outdated detection.
 */
class OutdatedSettingsTest extends WP_UnitTestCase
{
    /**
     * Install the queue table outside the per-test database transaction.
     */
    public static function set_up_before_class()
    {
        parent::set_up_before_class();

        \WebberZone\Image_Optimizer\Database::install();
    }

    /**
     * Remove the queue table after all tests in this class have run.
     */
    public static function tear_down_after_class()
    {
        \WebberZone\Image_Optimizer\Database::drop_table();

        parent::tear_down_after_class();
    }

    /**
     * Leave no queue rows behind.
     */
    public function tear_down()
    {
        \WebberZone\Image_Optimizer\Queue::clear();

        parent::tear_down();
    }

    /**
     * Arguments with a given WebP quality.
     *
     * @param int $quality WebP quality.
     * @return array<string, mixed>
     */
    private function args( int $quality ): array
    {
        return array(
            'formats'     => array( 'webp' ),
            'strip'       => true,
            'effort_webp' => 6,
            'effort_avif' => 4,
            'quality'     => array(
                'webp' => $quality,
                'avif' => 50,
            ),
            'lossless'    => true,
            'png_lossy'   => 95,
        );
    }

    /**
     * A quality change alters the fingerprint, an unrelated setting does not.
     */
    public function test_fingerprint_tracks_encoding_settings(): void
    {
        $a = Converter::fingerprint( 'webp', $this->args( 82 ), 'image/jpeg' );

        $this->assertNotSame( $a, Converter::fingerprint( 'webp', $this->args( 70 ), 'image/jpeg' ) );

        $other              = $this->args( 82 );
        $other['png_lossy'] = 60;
        $other['min_saving'] = 20;
        $this->assertSame( $a, Converter::fingerprint( 'webp', $other, 'image/jpeg' ) );
    }

    /**
     * A schema 2 record still reads and gains the fingerprint on rewrite.
     */
    public function test_schema_two_record_migrates(): void
    {
        $id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );

        update_post_meta(
            $id,
            Attachment_Meta::META_KEY,
            array(
                'v'       => 2,
                'updated' => 1,
                'files'   => array(
                    'a.jpg' => array(
                        'size' => 1000,
                        'webp' => array( 'bytes' => 400 ),
                    ),
                ),
            )
        );

        $record = Attachment_Meta::get( $id );
        $this->assertSame( 400, $record['files']['a.jpg']['webp']['bytes'] );

        Attachment_Meta::set( $id, $record );
        $this->assertSame( Attachment_Meta::SCHEMA, Attachment_Meta::get( $id )['v'] );
    }

    /**
     * The scanner selects only attachments whose fingerprint differs.
     */
    public function test_scanner_selects_outdated_attachments(): void
    {
        $args  = Converter::get_args();
        $stale = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
        $fresh = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
        $plain = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );

        $current = Converter::fingerprint( 'webp', $args, 'image/jpeg' );

        Attachment_Meta::set( $stale, array( 'files' => array( 'a.jpg' => array( 'size' => 1000, 'webp' => Attachment_Meta::converted_entry( 400, 82, false, 'deadbeef' ) ) ) ) );
        Attachment_Meta::set( $fresh, array( 'files' => array( 'a.jpg' => array( 'size' => 1000, 'webp' => Attachment_Meta::converted_entry( 400, 82, false, $current ) ) ) ) );
        Attachment_Meta::set( $plain, array( 'files' => array( 'a.jpg' => array( 'size' => 1000, 'webp' => Attachment_Meta::converted_entry( 400, 82 ) ) ) ) );

        $page = Scanner::get_outdated_ids( 500, 0 );

        $this->assertContains( $stale, $page['ids'] );
        $this->assertNotContains( $fresh, $page['ids'] );
        $this->assertNotContains( $plain, $page['ids'] );
    }

    public function test_outdated_conversion_leaves_unknown_and_unrequested_copies_alone(): void
    {
        $source = wp_tempnam('wzio-source');
        file_put_contents($source, base64_decode(\WebberZone\Image_Optimizer\Capabilities::PROBE_IMAGE));
        $existing = array('webp' => Attachment_Meta::converted_entry(100), 'avif' => Attachment_Meta::converted_entry(80));
        try {
            $args = $this->args(70);
            $args['outdated'] = true;
            $result = Converter::convert_file($source, $args, $existing);
            $this->assertSame($existing['webp'], $result['webp']);
            $this->assertSame($existing['avif'], $result['avif']);
        } finally {
            wp_delete_file($source);
        }
    }

}
