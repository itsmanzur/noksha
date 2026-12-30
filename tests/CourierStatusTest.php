<?php

declare(strict_types=1);

use Bepari\Shipping\Webhooks;
use PHPUnit\Framework\TestCase;

require_once BEPARI_DIR . 'src/Shipping/Webhooks.php';

final class CourierStatusTest extends TestCase {
    public function test_only_final_words_finish_an_order(): void {
        $expected = [
            'delivered' => ['delivered', 'Delivered', 'order.delivered', 'partial_delivered', 'order.partial-delivery', 'Delivery Completed'],
            'returned' => ['returned', 'order.returned', 'order.paid-return', 'Returned to merchant'],
            'shipped' => ['in_review', 'pending', 'hold', 'out_for_delivery', 'ready-for-delivery', 'delivery-in-progress',
                'order.assigned-for-delivery', 'delivered_approval_pending', 'partial_delivered_approval_pending', 'in transit'],
            '' => ['', 'undelivered', 'Delivery Failed', 'order.delivery-failed', 'failed_delivery', 'Not delivered',
                'agent-returning', 'order.return-in-progress', 'cancelled', 'cancelled_approval_pending', 'pickup failed', 'unknown'],
        ];
        foreach ($expected as $status => $words) {
            foreach ($words as $word) {
                $this->assertSame($status === '' ? null : $status, Webhooks::map_status($word), $word);
            }
        }
    }
}
