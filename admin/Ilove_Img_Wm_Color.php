<?php
namespace Ilove_Img_Wm;

/**
 * Converts the colour strings saved by the settings colour picker into RGB components.
 *
 * @since 3.0.0
 */
class Ilove_Img_Wm_Color {

    /**
     * Convert a colour string saved by the picker into RGB components.
     *
     * The Spectrum picker stores whatever the colour object stringifies to, so this accepts
     * #rgb, #rrggbb, #rrggbbaa, rgb()/rgba(), hsl()/hsla() and the CSS names the palette can
     * produce. Anything unrecognised falls back to black.
     *
     * @param string $raw The saved colour value.
     *
     * @return int[] Red, green and blue (0-255).
     *
     * @since 3.0.0
     */
    public function parse( string $raw ): array {
        $value = strtolower( trim( $raw ) );

        $names = array(
            'black'   => '000000',
            'white'   => 'ffffff',
            'red'     => 'ff0000',
            'lime'    => '00ff00',
            'blue'    => '0000ff',
            'yellow'  => 'ffff00',
            'aqua'    => '00ffff',
            'cyan'    => '00ffff',
            'fuchsia' => 'ff00ff',
            'magenta' => 'ff00ff',
            'gray'    => '808080',
            'grey'    => '808080',
            'silver'  => 'c0c0c0',
            'maroon'  => '800000',
            'olive'   => '808000',
            'green'   => '008000',
            'purple'  => '800080',
            'teal'    => '008080',
            'navy'    => '000080',
            'orange'  => 'ffa500',
        );
        if ( isset( $names[ $value ] ) ) {
            $value = '#' . $names[ $value ];
        }

        // Hex: #rgb, #rrggbb or #rrggbbaa (alpha ignored; opacity has its own setting).
        if ( preg_match( '/^#?([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value, $m ) ) {
            $hex = $m[1];
            if ( 3 === strlen( $hex ) ) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
            }
            return array( (int) hexdec( substr( $hex, 0, 2 ) ), (int) hexdec( substr( $hex, 2, 2 ) ), (int) hexdec( substr( $hex, 4, 2 ) ) );
        }

        // rgb(r, g, b) / rgba(r, g, b, a).
        if ( preg_match( '/^rgba?\(\s*(\d{1,3}(?:\.\d+)?)\s*,\s*(\d{1,3}(?:\.\d+)?)\s*,\s*(\d{1,3}(?:\.\d+)?)/', $value, $m ) ) {
            return array( min( 255, (int) round( (float) $m[1] ) ), min( 255, (int) round( (float) $m[2] ) ), min( 255, (int) round( (float) $m[3] ) ) );
        }

        // hsl(h, s%, l%) / hsla(h, s%, l%, a).
        if ( preg_match( '/^hsla?\(\s*(\d{1,3}(?:\.\d+)?)\s*,\s*(\d{1,3}(?:\.\d+)?)%\s*,\s*(\d{1,3}(?:\.\d+)?)%/', $value, $m ) ) {
            $h = fmod( (float) $m[1], 360 ) / 360;
            $s = min( 1.0, (float) $m[2] / 100 );
            $l = min( 1.0, (float) $m[3] / 100 );
            $q = $l < 0.5 ? $l * ( 1 + $s ) : $l + $s - $l * $s;
            $p = 2 * $l - $q;

            $channel = static function ( float $t ) use ( $p, $q ): int {
                $t = fmod( $t + 1, 1 );
                if ( $t < 1 / 6 ) {
                    $v = $p + ( $q - $p ) * 6 * $t;
                } elseif ( $t < 1 / 2 ) {
                    $v = $q;
                } elseif ( $t < 2 / 3 ) {
                    $v = $p + ( $q - $p ) * ( 2 / 3 - $t ) * 6;
                } else {
                    $v = $p;
                }
                return (int) round( $v * 255 );
            };

            return array( $channel( $h + 1 / 3 ), $channel( $h ), $channel( $h - 1 / 3 ) );
        }

        return array( 0, 0, 0 );
    }
}
