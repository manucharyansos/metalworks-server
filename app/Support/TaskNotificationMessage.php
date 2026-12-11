<?php

namespace App\Support;

use App\Models\TaskNotification;

final class TaskNotificationMessage
{
    public static function forLocale(TaskNotification $notification): string
    {
        $copy = __('task_notifications');
        $data = $notification->data ?? [];
        $key = $notification->type;
        if ($key === 'request.submitted') {
            $key .= '.' . ($data['request_type'] ?? 'reject');
        }
        if (!isset($copy[$key])) {
            return $notification->message;
        }

        $status = static fn ($value, $fallback = null) => $copy[$value] ?? $fallback ?? $value ?? $copy['pending'];
        $method = $data['confirmation_method'] ?? '';
        $price = $data['price'] ?? null;
        return strtr($copy[$key], [
            '{actor}' => $data['actor'] ?? '',
            '{factory}' => $data['factory'] ?? '',
            '{from}' => $status($data['from_status'] ?? '', $data['from_label'] ?? null),
            '{to}' => $status($data['to_status'] ?? '', $data['to_label'] ?? null),
            '{requestedStatus}' => $status($data['requested_status'] ?? null),
            '{reason}' => $copy[$data['reason'] ?? ''] ?? $data['reason'] ?? '',
            '{date}' => substr($data['proposed_date'] ?? '', 0, 10),
            '{deadline}' => substr($data['deadline'] ?? '—', 0, 10),
            '{note}' => empty($data['decision_note']) ? '' : '. ' . $data['decision_note'],
            '{noteText}' => $data['note'] ?? '',
            '{evidence}' => empty($data['confirmation_required']) ? $copy['optional'] : ($copy[$method] ?? '—'),
            '{priority}' => $copy[$data['priority'] ?? 'normal'] ?? '—',
            '{supplement}' => empty($data['needs_supplement']) ? '' : $copy['supplement'],
            '{fileName}' => $data['file_name'] ?? '',
            '{version}' => (string) ($data['version'] ?? ''),
            '{price}' => is_numeric($price) ? number_format((float) $price, 0, '.', ' ') . ' ֏' : '',
        ]);
    }
}
