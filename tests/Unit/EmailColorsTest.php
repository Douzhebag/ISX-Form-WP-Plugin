<?php
/**
 * Pure unit tests for the per-form email colors.
 *
 * @package InsightX_Form\Tests\Unit
 */

require_once dirname( __DIR__, 2 ) . '/src/AjaxHandler.php';

use ISXF\Ajax\EmailToolsController;
use PHPUnit\Framework\TestCase;

/**
 * @covers \ISXF\Ajax\AbstractAjaxController
 */
class EmailColorsTest extends TestCase {

    private function colors( string $hex ): array {
        $method = new ReflectionMethod( EmailToolsController::class, 'email_colors' );
        $method->setAccessible( true );
        return $method->invoke( new EmailToolsController(), $hex );
    }

    public function test_empty_or_invalid_color_keeps_the_default_blue(): void {
        $default = [ 'accent' => '#0079ff', 'soft' => '#e6f2ff', 'text' => '#0079ff', 'on_accent' => '#ffffff' ];

        $this->assertSame( $default, $this->colors( '' ) );
        $this->assertSame( $default, $this->colors( 'red;}' ) );
    }

    public function test_dark_accent_gets_white_button_text(): void {
        $this->assertSame(
            [ 'accent' => '#006b45', 'soft' => '#e6f0ec', 'text' => '#006b45', 'on_accent' => '#ffffff' ],
            $this->colors( '#006b45' )
        );
    }

    public function test_pale_accent_gets_dark_text(): void {
        $colors = $this->colors( '#ffe066' );

        $this->assertSame( '#0f172a', $colors['text'] );
        $this->assertSame( '#0f172a', $colors['on_accent'] );
    }

    public function test_short_hex_matches_its_long_form(): void {
        $this->assertSame( $this->colors( '#aabbcc' )['soft'], $this->colors( '#abc' )['soft'] );
    }
}
