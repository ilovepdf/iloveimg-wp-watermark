<?php
namespace Ilove_Img_Wm;

/**
 * Builds and styles the overlay image uploaded to the iLoveIMG API as a watermark.
 *
 * WHY the styling happens here and not in the API request:
 * every watermark is sent as a `type=image` element (the API's native `type=text` element
 * returns `DamagedFile`), and the API ignores element-level opacity, rotation and width on
 * `type=image` elements. Size, rotation and opacity are therefore baked into the overlay's
 * pixels with GD before upload.
 *
 * All methods work on true-colour GD images with an alpha channel (0 = opaque, 127 = transparent).
 *
 * @since 3.0.0
 */
class Ilove_Img_Wm_Overlay {

    /**
     * GD's largest built-in bitmapped font (9×15 px per char), used when no TTF is available.
     *
     * @since 3.0.0
     */
    private const GD_FONT = 5;

    /**
     * Colour parser used for the text ink.
     *
     * @var Ilove_Img_Wm_Color $color
     *
     * @since 3.0.0
     * @access private
     */
    private Ilove_Img_Wm_Color $color;

    /**
     * Font resolver used for the text face.
     *
     * @var Ilove_Img_Wm_Font_Resolver $fonts
     *
     * @since 3.0.0
     * @access private
     */
    private Ilove_Img_Wm_Font_Resolver $fonts;

    /**
     * Constructor.
     *
     * @param Ilove_Img_Wm_Color|null         $color Colour parser (defaults to the standard one).
     * @param Ilove_Img_Wm_Font_Resolver|null $fonts Font resolver (defaults to the standard one).
     *
     * @since 3.0.0
     */
    public function __construct( ?Ilove_Img_Wm_Color $color = null, ?Ilove_Img_Wm_Font_Resolver $fonts = null ) {
        $this->color = $color ?? new Ilove_Img_Wm_Color();
        $this->fonts = $fonts ?? new Ilove_Img_Wm_Font_Resolver();
    }

    /**
     * Whether GD can rotate images on this server.
     *
     * @return bool
     *
     * @since 3.0.0
     */
    public function can_rotate(): bool {
        return function_exists( 'imagerotate' );
    }

    /**
     * Rasterise the configured text onto a transparent canvas.
     *
     * With a target width the text is drawn at the font size that produces that width, so small
     * stamps stay crisp (see the note in the body). Without one it is drawn at 72pt. If
     * FreeType/TTF is unavailable the renderer falls back to GD's built-in bitmapped font so
     * text always renders without a fatal; that font cannot be resized, so style() scales it.
     *
     * @param array $options      The decoded 'iloveimg_options_watermark' option.
     * @param int   $target_width Desired width in pixels of the whole text image, or 0 for the default size.
     *
     * @throws \RuntimeException When the GD extension is entirely absent.
     *
     * @return \GdImage The text image (not yet rotated or faded).
     *
     * @since 3.0.0
     */
    public function render_text( array $options, int $target_width = 0 ): \GdImage {

        if ( ! function_exists( 'imagecreatetruecolor' ) ) {
            throw new \RuntimeException( esc_html__( 'Image library (GD) is required to render text watermarks.', 'iloveimg-watermark' ) );
        }

        // Extract and validate text settings.
        $text      = isset( $options['iloveimg_field_text'] ) ? trim( (string) $options['iloveimg_field_text'] ) : '';
        $text      = '' !== $text ? $text : 'Sample';
        $text      = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 100 ) : substr( $text, 0, 100 );
        $color_raw = isset( $options['iloveimg_field_text_color'] ) ? (string) $options['iloveimg_field_text_color'] : '';
        $family    = isset( $options['iloveimg_field_text_family'] ) ? (string) $options['iloveimg_field_text_family'] : '';
        $bold      = ! empty( $options['iloveimg_field_text_bold'] );
        $italic    = ! empty( $options['iloveimg_field_text_italic'] );

        // Resolve a usable TTF font (cascade: bundled → system → '').
        $font_file = $this->fonts->resolve( $family, $bold, $italic );
        $use_ttf   = '' !== $font_file && function_exists( 'imagettfbbox' ) && function_exists( 'imagettftext' );

        list( $r, $g, $b ) = $this->color->parse( $color_raw );

        $size    = 72.0; // Default render size, crisp enough to be scaled by style().
        $padding = 10;
        $layout  = $this->measure_text( $text, $font_file, $use_ttf, $size, $padding );

        // With a target width, draw at the size that produces it instead of shrinking a big render:
        // downscaling thin strokes blends them with the transparent background, so small stamps
        // nearly vanish. Glyph widths are not perfectly linear in font size (hinting), so refine.
        if ( 0 < $target_width && $layout['use_ttf'] ) {
            for ( $pass = 0; $pass < 3; ++$pass ) {
                if ( 1 >= abs( $layout['width'] - $target_width ) ) {
                    break;
                }

                $size    = max( 1.0, $size * $target_width / $layout['width'] );
                $padding = max( 1, (int) round( 10 * $size / 72 ) ); // Keep the margin proportional.
                $layout  = $this->measure_text( $text, $font_file, true, $size, $padding );
            }
        }

        $img = $this->transparent_canvas( $layout['width'], $layout['height'] );
        $ink = imagecolorallocate( $img, $r, $g, $b );

        if ( $layout['use_ttf'] ) {
            imagettftext( $img, $size, 0, $layout['baseline_x'], $layout['baseline_y'], $ink, $font_file, $text );
        } else {
            // Fallback: GD built-in bitmapped font — no TTF/FreeType required.
            imagestring( $img, self::GD_FONT, $layout['baseline_x'], $layout['baseline_y'], $text, $ink );
        }

        return $img;
    }

    /**
     * Measure the canvas a line of text needs, and where to draw it on that canvas.
     *
     * @param string $text      The text.
     * @param string $font_file TTF path, or '' to use GD's built-in font.
     * @param bool   $use_ttf   Whether TTF rendering is available.
     * @param float  $size      Font size in points (ignored for the built-in font).
     * @param int    $padding   Margin in pixels around the text.
     *
     * @return array{width:int,height:int,baseline_x:int,baseline_y:int,use_ttf:bool} The canvas size,
     *               the draw position, and whether TTF is actually used (false after a measuring failure).
     *
     * @since 3.0.0
     */
    private function measure_text( string $text, string $font_file, bool $use_ttf, float $size, int $padding ): array {
        if ( $use_ttf ) {
            $bbox = imagettfbbox( $size, 0, $font_file, $text );
            if ( false !== $bbox ) {
                // imagettfbbox at angle 0 returns eight coordinates (four corners).
                // Indices 4 and 5 are the upper-right corner; 0 and 1 are the lower-left.
                // The y-axis is positive downward, so height is the absolute difference of y values.
                $text_width  = (int) abs( $bbox[4] - $bbox[0] );
                $text_height = (int) abs( $bbox[5] - $bbox[1] );

                return array(
                    'width'      => $text_width + $padding * 2,
                    'height'     => $text_height + $padding * 2,
                    'baseline_x' => $padding - (int) $bbox[6],
                    'baseline_y' => $padding + $text_height - (int) abs( $bbox[1] ),
                    'use_ttf'    => true,
                );
            }
            // imagettfbbox failed unexpectedly: fall through to the built-in font sizing.
        }

        // GD built-in font: 9×15 px per character.
        return array(
            'width'      => imagefontwidth( self::GD_FONT ) * strlen( $text ) + $padding * 2,
            'height'     => imagefontheight( self::GD_FONT ) + $padding * 2,
            'baseline_x' => $padding,
            'baseline_y' => $padding,
            'use_ttf'    => false,
        );
    }

    /**
     * Load an overlay image from a local file or a public URL.
     *
     * @param string $source   Local filesystem path, or public URL when $is_local is false.
     * @param bool   $is_local Whether $source is a local path.
     *
     * @return \GdImage|null The image on a true-colour canvas (so palette/GIF sources support
     *                       the alpha filter), or null when it could not be fetched or decoded.
     *
     * @since 3.0.0
     */
    public function load_image( string $source, bool $is_local ): ?\GdImage {
        if ( ! function_exists( 'imagecreatefromstring' ) ) {
            return null;
        }

        if ( $is_local ) {
            $bytes = file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local uploads file.
        } else {
            // limit_response_size caps the download at 10 MB before the body is buffered in memory.
            $args = array(
                'timeout'             => 15,
                'limit_response_size' => 10 * 1024 * 1024,
            );
            if ( wp_parse_url( $source, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
                // A request to this very site (dev sites use self-signed certificates): verify the
                // certificate the way WordPress core does for its own loopback requests.
                $args['sslverify'] = apply_filters( 'https_local_ssl_verify', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
            }

            $response = wp_remote_get( $source, $args );
            if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
                $bytes = false;
            } else {
                // Guard: reject unexpected Content-Type (attacker-controlled; cheap pre-filter only).
                $allowed_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
                $content_type  = wp_remote_retrieve_header( $response, 'content-type' );
                // Strip parameters (e.g. "image/jpeg; charset=…") for comparison.
                $mime = strtolower( trim( explode( ';', (string) $content_type, 2 )[0] ) );
                $body = wp_remote_retrieve_body( $response );
                // Guard: authoritative validation against the payload — reject bytes whose file
                // signature does not match a known image format.
                if ( ! in_array( $mime, $allowed_types, true ) || ! $this->is_valid_image_signature( $body ) ) {
                    $bytes = false;
                } else {
                    $bytes = $body;
                }
            }
        }

        if ( ! is_string( $bytes ) || '' === $bytes ) {
            return null;
        }

        $src = imagecreatefromstring( $bytes );
        if ( false === $src ) {
            return null;
        }

        $w   = imagesx( $src );
        $h   = imagesy( $src );
        $img = $this->transparent_canvas( $w, $h );
        imagecopy( $img, $src, 0, 0, 0, 0, $w, $h );
        imagedestroy( $src );

        return $img;
    }

    /**
     * Check whether the leading bytes of a buffer match a known image file signature.
     *
     * Content-Type headers are attacker-controlled and serve only as a cheap pre-filter;
     * this method provides the authoritative validation against the untrusted payload itself.
     *
     * @param string $bytes The raw image bytes (may be a truncated download).
     *
     * @return bool True when the buffer starts with a JPEG, PNG, GIF, or WEBP signature.
     *
     * @since 3.0.0
     */
    private function is_valid_image_signature( string $bytes ): bool {
        if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
            return true; // JPEG: FF D8 FF.
        }
        if ( str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ) ) {
            return true; // PNG: 89 50 4E 47 0D 0A 1A 0A.
        }
        if ( str_starts_with( $bytes, 'GIF87a' ) || str_starts_with( $bytes, 'GIF89a' ) ) {
            return true; // GIF87a or GIF89a.
        }
        if ( strlen( $bytes ) >= 12 && str_starts_with( $bytes, 'RIFF' ) && substr( $bytes, 8, 4 ) === 'WEBP' ) {
            return true; // WEBP: RIFF at 0-3, WEBP at 8-11.
        }
        return false;
    }

    /**
     * Apply the configured size, rotation and opacity to an overlay, in that order.
     *
     * Scaling comes first so the width matches the settings preview (stamp width = size% of the
     * image, then rotated); opacity is last so rotated corners and resampled edges are faded too.
     *
     * @param \GdImage $img          The overlay (consumed; use the returned image).
     * @param int      $target_width Width in pixels to scale to, or 0 to keep the current size.
     * @param int      $rotation     Clockwise degrees (0-359), 0 for none.
     * @param int      $opacity      Opacity from 1 (almost invisible) to 100 (unchanged).
     *
     * @return \GdImage The styled overlay.
     *
     * @since 3.0.0
     */
    public function style( \GdImage $img, int $target_width, int $rotation, int $opacity ): \GdImage {
        $img = $this->scale_to_width( $img, $target_width );
        $img = $this->rotate( $img, $rotation );
        $this->fade( $img, $opacity );

        return $img;
    }

    /**
     * Write a GD image to a temp .png file and destroy the GD resource.
     *
     * @param \GdImage $img The GD image to persist (destroyed by this method).
     *
     * @throws \RuntimeException When the PNG cannot be written.
     *
     * @return string Absolute path to the temp PNG; the caller must delete it.
     *
     * @since 3.0.0
     */
    public function save_png( \GdImage $img ): string {
        $tmp_base = wp_tempnam( 'iloveimg-wm', get_temp_dir() );
        $png_path = $tmp_base . '.png';

        // wp_tempnam creates a placeholder at $tmp_base; clean it up and write PNG at the .png path.
        wp_delete_file( $tmp_base );
        $written = imagepng( $img, $png_path );
        imagedestroy( $img );

        if ( false === $written ) {
            throw new \RuntimeException( esc_html__( 'Could not write the temporary watermark image.', 'iloveimg-watermark' ) );
        }

        return $png_path;
    }

    /**
     * Create a fully transparent true-colour canvas that keeps its alpha channel.
     *
     * @param int $width  Width in pixels.
     * @param int $height Height in pixels.
     *
     * @return \GdImage The canvas.
     *
     * @since 3.0.0
     */
    private function transparent_canvas( int $width, int $height ): \GdImage {
        $img = imagecreatetruecolor( max( 1, $width ), max( 1, $height ) );
        $this->keep_alpha( $img );
        imagefill( $img, 0, 0, imagecolorallocatealpha( $img, 0, 0, 0, 127 ) ); // 127 = fully transparent.

        return $img;
    }

    /**
     * Make a GD image keep (not blend away) its alpha channel when drawn on and saved.
     *
     * @param \GdImage $img The GD image, modified in place.
     *
     * @return void
     *
     * @since 3.0.0
     */
    private function keep_alpha( \GdImage $img ): void {
        imagealphablending( $img, false ); // Disable blending so transparent pixels stay transparent.
        imagesavealpha( $img, true );      // Preserve the alpha channel in the saved PNG.
    }

    /**
     * Scale an image to a width, keeping its aspect ratio and transparency.
     *
     * @param \GdImage $img          The image (consumed when scaled).
     * @param int      $target_width Width in pixels; 0 (or within 1px of the current width) leaves it unchanged.
     *
     * @return \GdImage The scaled image, or the original when no scaling is needed.
     *
     * @since 3.0.0
     */
    private function scale_to_width( \GdImage $img, int $target_width ): \GdImage {
        $w = imagesx( $img );
        $h = imagesy( $img );

        if ( 0 >= $target_width || 1 >= abs( $target_width - $w ) ) { // A 1px rounding gap isn't worth a blurring resample.
            return $img;
        }

        $scaled = $this->transparent_canvas( $target_width, (int) round( $h * $target_width / $w ) );
        imagecopyresampled( $scaled, $img, 0, 0, 0, 0, imagesx( $scaled ), imagesy( $scaled ), $w, $h );
        imagedestroy( $img );

        return $scaled;
    }

    /**
     * Rotate a GD image clockwise onto a transparent canvas.
     *
     * The canvas grows to fit the rotated image and the new corners stay transparent.
     * GD rotates counter-clockwise, hence the negated angle.
     *
     * @param \GdImage $img     The GD image (consumed when rotated).
     * @param int      $degrees Clockwise degrees (0-359).
     *
     * @return \GdImage The rotated image, or the original when no rotation is needed or possible.
     *
     * @since 3.0.0
     */
    private function rotate( \GdImage $img, int $degrees ): \GdImage {
        if ( 0 === $degrees % 360 || ! $this->can_rotate() ) {
            return $img;
        }

        $rotated = imagerotate( $img, -$degrees, imagecolorallocatealpha( $img, 0, 0, 0, 127 ) );
        if ( false === $rotated ) {
            return $img;
        }

        imagedestroy( $img );
        $this->keep_alpha( $rotated );

        return $rotated;
    }

    /**
     * Bake an opacity percentage into a GD image's alpha channel.
     *
     * GD alpha runs 0 (opaque) to 127 (transparent). Each pixel's coverage is multiplied by the
     * opacity, so soft edges fade proportionally. (GD's colorize filter is not an option: it adds
     * a constant to the alpha, which erases every pixel that is less solid than the fade amount,
     * i.e. all antialiased edges and thin strokes.)
     *
     * @param \GdImage $img             The GD image, modified in place.
     * @param int      $opacity_percent Opacity from 1 (almost invisible) to 100 (unchanged).
     *
     * @return void
     *
     * @since 3.0.0
     */
    private function fade( \GdImage $img, int $opacity_percent ): void {
        if ( 100 <= $opacity_percent ) {
            return;
        }

        $this->keep_alpha( $img );

        // Multiply every pixel's coverage by the opacity (what CSS opacity / ImageMagick do).
        // Precompute the 128 possible GD alpha values once instead of per pixel.
        $alpha_map = array();
        for ( $alpha = 0; $alpha <= 127; $alpha++ ) {
            $alpha_map[ $alpha ] = 127 - (int) round( ( 127 - $alpha ) * $opacity_percent / 100 );
        }

        $width  = imagesx( $img );
        $height = imagesy( $img );
        for ( $y = 0; $y < $height; $y++ ) {
            for ( $x = 0; $x < $width; $x++ ) {
                $color = imagecolorat( $img, $x, $y );
                $alpha = ( $color >> 24 ) & 0x7F;
                if ( 127 === $alpha ) {
                    continue; // Already fully transparent.
                }

                $faded = $alpha_map[ $alpha ];
                if ( $faded !== $alpha ) {
                    imagesetpixel( $img, $x, $y, ( $color & 0x00FFFFFF ) | ( $faded << 24 ) );
                }
            }
        }
    }
}
