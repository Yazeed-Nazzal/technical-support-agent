<?php

namespace App\Services;

use Laravel\Ai\Responses\Data\ToolResult;

class VerifiedDiagnosis
{
    /**
     * Render only verified statuses from this turn, keyed by order and course.
     *
     * @param  iterable<ToolResult>  $results
     */
    public function render(iterable $results): ?string
    {
        $lines = [];
        foreach ($results as $result) {
            $payload = json_decode($result->text(), true);
            if (! in_array($result->name, ['GetOrderStatus', 'GetPaymentStatus', 'CheckEnrollment'], true)) {
                continue;
            }
            if (! $result->successful() || ($payload['success'] ?? null) !== true) {
                $lines['error:'.$result->name.':'.$result->id] = match ($payload['error_code'] ?? null) {
                    'ORDER_NOT_FOUND' => 'ما لقينا الطلب بحسابك.',
                    'COURSE_NOT_IN_ORDER' => 'الدورة مش ضمن هالطلب.',
                    default => 'ما قدرنا نكمّل أحد الفحوصات.',
                };

                continue;
            }

            $data = $payload['data'];
            $line = match ($result->name) {
                'GetOrderStatus' => 'حالة الطلب #'.$data['order_id'].': '.(['pending' => 'قيد الانتظار', 'confirmed' => 'مؤكد', 'completed' => 'مكتمل', 'cancelled' => 'ملغي'][$data['status']]),
                'GetPaymentStatus' => 'الدفع للطلب #'.$data['order_id'].': '.(['paid' => 'ناجح', 'refunded' => 'مسترد', 'pending' => 'قيد الانتظار', 'failed' => 'فشل', 'no_attempts' => 'ما في محاولات دفع'][$data['status']]),
                default => 'التسجيل بالدورة #'.$data['course_id'].' (الطلب #'.$data['order_id'].'): '.(['active' => 'فعّال', 'inactive' => 'مش فعّال', 'cancelled' => 'ملغي', 'missing' => 'ما لقينا تسجيل'][$data['status']]),
            };
            $lines[$result->name.':'.$data['order_id'].':'.($data['course_id'] ?? '')] = $line;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }
}
