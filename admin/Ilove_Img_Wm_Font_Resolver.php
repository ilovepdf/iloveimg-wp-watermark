<?php
namespace Ilove_Img_Wm;

/**
 * Resolves the settings font family + style to a TTF file usable by GD.
 *
 * @since 3.0.0
 */
class Ilove_Img_Wm_Font_Resolver {

    /**
     * Resolve a usable TTF font file path, or return '' to signal the GD built-in fallback.
     *
     * The resolution cascade is:
     *   1. BUNDLED  — ILOVE_IMG_WM_FONTS_DIR (admin/fonts/). DejaVu TTFs are added separately;
     *                 see admin/fonts/README.md for how to add or replace them.
     *   2. SYSTEM   — common known TTF paths on Linux (DejaVu/Liberation), Windows (arial/
     *                 times/cour variants), and macOS (/Library/Fonts, /System/Library/Fonts).
     *   3. ''       — no TTF found; the caller renders with GD's built-in bitmapped font.
     *
     * Family mapping (UI name → base family used for file lookup):
     *   Times New Roman → serif | Courier New → mono | everything else → sans. On Windows,
     *   Verdana, Comic Sans MS and Impact use their own font files when installed.
     *
     * Style mapping (bold/italic flags → variant suffix):
     *   bold+italic → BoldItalic | bold → Bold | italic → Italic | neither → Regular.
     *
     * Only paths that actually file_exists() are returned.
     *
     * @param string $family The font family name from the settings (e.g. 'Arial', 'Courier').
     * @param bool   $bold   Whether bold style is requested.
     * @param bool   $italic Whether italic style is requested.
     *
     * @return string Absolute path to a usable .ttf file, or '' when none is found.
     *
     * @since 3.0.0
     */
    public function resolve( string $family, bool $bold, bool $italic ): string {

        // Map the UI family name to the base family we have font files for.
        if ( 'Times New Roman' === $family ) {
            $base = 'serif';
        } elseif ( in_array( $family, array( 'Courier', 'Courier New' ), true ) ) { // The settings UI saves "Courier New".
            $base = 'mono';
        } else {
            $base = 'sans';
        }

        // Map bold/italic flags to a style variant name.
        if ( $bold && $italic ) {
            $style = 'BoldItalic';
        } elseif ( $bold ) {
            $style = 'Bold';
        } elseif ( $italic ) {
            $style = 'Italic';
        } else {
            $style = 'Regular';
        }

        // 1. Bundled DejaVu TTFs (see admin/fonts/README.md for how to add them).
        $bundled_map = array(
            'sans'  => array(
                'Regular'    => 'DejaVuSans.ttf',
                'Bold'       => 'DejaVuSans-Bold.ttf',
                'Italic'     => 'DejaVuSans-Oblique.ttf',
                'BoldItalic' => 'DejaVuSans-BoldOblique.ttf',
            ),
            'serif' => array(
                'Regular'    => 'DejaVuSerif.ttf',
                'Bold'       => 'DejaVuSerif-Bold.ttf',
                'Italic'     => 'DejaVuSerif.ttf',         // No italic variant; fall back to regular.
                'BoldItalic' => 'DejaVuSerif-Bold.ttf',    // No bold-italic; fall back to bold.
            ),
            'mono'  => array(
                'Regular'    => 'DejaVuSansMono.ttf',
                'Bold'       => 'DejaVuSansMono-Bold.ttf',
                'Italic'     => 'DejaVuSansMono.ttf',      // No italic variant; fall back to regular.
                'BoldItalic' => 'DejaVuSansMono-Bold.ttf', // No bold-italic; fall back to bold.
            ),
        );

        if ( defined( 'ILOVE_IMG_WM_FONTS_DIR' ) ) {
            $candidate = ILOVE_IMG_WM_FONTS_DIR . $bundled_map[ $base ][ $style ];
            if ( file_exists( $candidate ) ) {
                return $candidate;
            }
        }

        // 2. System font paths — probe common locations on each platform.
        $system_candidates = array();

        if ( 'Linux' === PHP_OS_FAMILY ) {
            $linux_map         = array(
                'sans'  => array(
                    'Regular'    => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
                    ),
                    'Bold'       => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
                    ),
                    'Italic'     => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Oblique.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSans-Italic.ttf',
                    ),
                    'BoldItalic' => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSans-BoldOblique.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSans-BoldItalic.ttf',
                    ),
                ),
                'serif' => array(
                    'Regular'    => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSerif.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSerif-Regular.ttf',
                    ),
                    'Bold'       => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSerif-Bold.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSerif-Bold.ttf',
                    ),
                    'Italic'     => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSerif-Italic.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSerif-Italic.ttf',
                    ),
                    'BoldItalic' => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSerif-BoldItalic.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationSerif-BoldItalic.ttf',
                    ),
                ),
                'mono'  => array(
                    'Regular'    => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationMono-Regular.ttf',
                    ),
                    'Bold'       => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSansMono-Bold.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationMono-Bold.ttf',
                    ),
                    'Italic'     => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSansMono-Oblique.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationMono-Italic.ttf',
                    ),
                    'BoldItalic' => array(
                        '/usr/share/fonts/truetype/dejavu/DejaVuSansMono-BoldOblique.ttf',
                        '/usr/share/fonts/truetype/liberation/LiberationMono-BoldItalic.ttf',
                    ),
                ),
            );
            $system_candidates = $linux_map[ $base ][ $style ];
        } elseif ( 'Windows' === PHP_OS_FAMILY ) {
            $win_map = array(
                'sans'  => array(
                    'Regular'    => 'C:/Windows/Fonts/arial.ttf',
                    'Bold'       => 'C:/Windows/Fonts/arialbd.ttf',
                    'Italic'     => 'C:/Windows/Fonts/ariali.ttf',
                    'BoldItalic' => 'C:/Windows/Fonts/arialbi.ttf',
                ),
                'serif' => array(
                    'Regular'    => 'C:/Windows/Fonts/times.ttf',
                    'Bold'       => 'C:/Windows/Fonts/timesbd.ttf',
                    'Italic'     => 'C:/Windows/Fonts/timesi.ttf',
                    'BoldItalic' => 'C:/Windows/Fonts/timesbi.ttf',
                ),
                'mono'  => array(
                    'Regular'    => 'C:/Windows/Fonts/cour.ttf',
                    'Bold'       => 'C:/Windows/Fonts/courbd.ttf',
                    'Italic'     => 'C:/Windows/Fonts/couri.ttf',
                    'BoldItalic' => 'C:/Windows/Fonts/courbi.ttf',
                ),
            );
            // Families with their own Windows font files take priority over the generic base face.
            $win_family_map = array(
                'Verdana'       => array(
                    'Regular'    => 'verdana.ttf',
                    'Bold'       => 'verdanab.ttf',
                    'Italic'     => 'verdanai.ttf',
                    'BoldItalic' => 'verdanaz.ttf',
                ),
                'Comic Sans MS' => array(
                    'Regular'    => 'comic.ttf',
                    'Bold'       => 'comicbd.ttf',
                    'Italic'     => 'comici.ttf',
                    'BoldItalic' => 'comicz.ttf',
                ),
                'Impact'        => array(
                    'Regular'    => 'impact.ttf',
                    'Bold'       => 'impact.ttf',
                    'Italic'     => 'impact.ttf',
                    'BoldItalic' => 'impact.ttf',
                ),
            );
            if ( isset( $win_family_map[ $family ] ) ) {
                $system_candidates[] = 'C:/Windows/Fonts/' . $win_family_map[ $family ][ $style ];
            }
            $system_candidates[] = $win_map[ $base ][ $style ];
        } elseif ( 'Darwin' === PHP_OS_FAMILY ) {
            // macOS: common font locations for sans/serif/mono.
            // Bold and italic variants are not mapped here; GD will render them unstyled using the regular face.
            if ( 'sans' === $base ) {
                $system_candidates = array(
                    '/Library/Fonts/Arial.ttf',
                    '/System/Library/Fonts/Supplemental/Arial.ttf',
                );
            } elseif ( 'serif' === $base ) {
                $system_candidates = array(
                    '/Library/Fonts/Times New Roman.ttf',
                    '/System/Library/Fonts/Supplemental/Times New Roman.ttf',
                );
            } else {
                $system_candidates = array(
                    '/Library/Fonts/Courier New.ttf',
                    '/System/Library/Fonts/Supplemental/Courier New.ttf',
                );
            }
        }

        foreach ( $system_candidates as $candidate ) {
            if ( file_exists( $candidate ) ) {
                return $candidate;
            }
        }

        // 3. No TTF found — signal the caller to use GD's built-in bitmapped font.
        return '';
    }
}
