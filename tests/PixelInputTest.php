<?php

declare(strict_types=1);

use Bepari\Analytics\PixelInput;
use PHPUnit\Framework\TestCase;

require_once BEPARI_DIR . 'src/Analytics/PixelInput.php';

final class PixelInputTest extends TestCase {
    public function test_meta_id_from_what_sellers_paste(): void {
        $id = '123456789012345';
        $code = "<script>!function(f,b,e,v,n,t,s){n.version='2.0';}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');\n"
            . "fbq('init', '{$id}');\nfbq('track', 'PageView');</script>\n"
            . "<noscript><img height=\"1\" width=\"1\" src=\"https://www.facebook.com/tr?id={$id}&ev=PageView&noscript=1\"/></noscript>";
        $this->assertSame($id, PixelInput::meta($id));
        $this->assertSame($id, PixelInput::meta(" 1234 5678 9012 345 "));
        $this->assertSame($id, PixelInput::meta('১২৩৪৫৬৭৮৯০১২৩৪৫'));
        $this->assertSame($id, PixelInput::meta($code));
        $this->assertSame($id, PixelInput::meta(substr($code, (int) strpos($code, '<noscript>'))));
        $this->assertSame($id, PixelInput::meta("https://business.facebook.com/events_manager2/list/dataset/{$id}/overview?business_id=999"));
        $this->assertSame('', PixelInput::meta('my pixel 12 and 34'));
        $this->assertSame('', PixelInput::meta('EAAB1234'));
        $this->assertSame('', PixelInput::meta(''));
    }

    public function test_test_code_is_not_a_user_name(): void {
        $this->assertSame('TEST12345', PixelInput::test_code(' test12345 '));
        $this->assertSame('', PixelInput::test_code('admin'));
    }

    public function test_ga4_and_tiktok(): void {
        $this->assertSame('G-AB12CD34EF', PixelInput::ga4('<script async src="https://www.googletagmanager.com/gtag/js?id=G-AB12CD34EF"></script>'));
        $this->assertSame('G-TEST123', PixelInput::ga4('g-test123'));
        $this->assertSame('', PixelInput::ga4('UA-12345-1'));
        $this->assertSame('C4ABCDEFGH1234567890', PixelInput::tiktok("ttq.load('C4ABCDEFGH1234567890'); ttq.page();"));
        $this->assertSame('C4ABCDEFGH1234567890', PixelInput::tiktok('C4ABCDEFGH1234567890'));
        $this->assertSame('', PixelInput::tiktok('not an id'));
    }
}
