<?php

namespace Tests\Feature;

use App\Models\TaskNotification;
use App\Support\TaskNotificationMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CompanyLocaleMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_language_follows_each_request_and_preserves_employee_input(): void
    {
        Route::get('api/test-localized-response', fn () => response()->json([
            'message' => 'Unauthenticated.', 'data' => ['note' => 'Unauthenticated.'],
        ], 401));

        foreach (['ru-RU' => ['ru', 'Войдите в систему.'], 'hy' => ['hy', 'Մուտք գործեք համակարգ։'], 'en' => ['en', 'Unauthenticated.']] as $header => [$locale, $message]) {
            $this->getJson('/api/test-localized-response', ['X-Locale' => $header])
                ->assertStatus(401)->assertHeader('Content-Language', $locale)
                ->assertJsonPath('message', $message)->assertJsonPath('data.note', 'Unauthenticated.');
        }
    }

    public function test_registration_errors_follow_the_selected_language(): void
    {
        foreach (['hy', 'ru', 'en'] as $locale) {
            $response = $this->postJson('/api/register', [], ['X-Locale' => $locale])
                ->assertUnprocessable()->assertHeader('Content-Language', $locale);
            $errors[$locale] = $response->json('errors.email.0');
            $this->assertNotEmpty($errors[$locale]);
        }
        $this->assertCount(3, array_unique($errors));
    }

    public function test_saved_notification_keeps_the_original_employee_note_in_each_language(): void
    {
        $notification = new TaskNotification(['type' => 'step.finish_returned', 'message' => 'original', 'data' => ['note' => 'Չափը 8 մմ']]);
        foreach (['ru' => 'Инженер', 'en' => 'The engineer', 'hy' => 'Ինժեները'] as $locale => $prefix) {
            app()->setLocale($locale);
            $text = TaskNotificationMessage::forLocale($notification);
            $this->assertStringStartsWith($prefix, $text);
            $this->assertStringEndsWith('Չափը 8 մմ', $text);
        }
    }
}
