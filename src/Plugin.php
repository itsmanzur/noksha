<?php
/**
 * Boots Bepari after WordPress has loaded.
 *
 * @package Bepari
 */

namespace Bepari;

use Bepari\Admin\Menu;
use Bepari\Admin\Privacy;
use Bepari\Front\Assets;
use Bepari\I18n\Locale;
use Bepari\Orders\Repository as Orders;
use Bepari\Pages\PostType;
use Bepari\Payments\WalletVerifier;
use Bepari\Rest\Controller;

final class Plugin {
    private static ?self $instance = null;

    public static function instance(): self {
        return self::$instance ??= new self();
    }

    public function boot(): void {
        Activator::maybe_upgrade();
        WalletVerifier::register_hooks();
        add_action('before_woocommerce_init', [\Bepari\Orders\WcBridge::class, 'declare_hpos_compat']);
        add_action('plugins_loaded', [\Bepari\Orders\WcBridge::class, 'register_hooks'], 20);
        add_action('plugins_loaded', [\Bepari\Front\CachePurge::class, 'register_hooks'], 20);
        add_action('bepari_order_status_changed', [Orders::class, 'on_status_changed'], 10, 3);
        add_action('bepari_order_status_changed', [\Bepari\Analytics\Capi::class, 'on_status_changed'], 30, 3);
        (new Locale())->register();
        (new PostType())->register();
        (new Menu())->register();
        (new Privacy())->register();
        (new Controller())->register();
        (new Assets())->register();
        \Bepari\Front\BuyerConfirm::register();
        \Bepari\Front\TrackOrder::register();
        \Bepari\Front\Confirmation::register();
        \Bepari\Leads\Reminders::register();
        \Bepari\Reviews\Reviews::register();
        \Bepari\Support\CronWatch::register();
        \Bepari\Support\Failures::register();
        \Bepari\Support\Cleanup::register();
        \Bepari\Privacy\PersonalData::register();
        \Bepari\Notify\SmsBalance::register();
    }
}
