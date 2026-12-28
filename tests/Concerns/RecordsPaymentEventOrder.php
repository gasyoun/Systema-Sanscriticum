<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Mail\CourseWelcomeMail;
use App\Mail\PurchaseConfirmationMail;
use App\Mail\StudentWelcomeMail;
use App\Models\Payment;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Webhooks\TochkaWebhookTest;

/**
 * H9172 — общая часть набора payment-event-order: подпись вебхука Точки
 * тестовой парой из TochkaWebhookTest (второй ключ в репозиторий не
 * добавляется), протокол шагов и детектор двойной выдачи.
 *
 * Протокол: H9172_LEDGER_PATH=<file> пишет по одной JSON-строке на шаг
 * (без переменной файл не пишется). Отчёт:
 * docs/reports/PAYMENT_EVENT_ORDER_H9172_2026-12-28.md
 */
trait RecordsPaymentEventOrder
{
    private const WEBHOOK_ROUTE = '/api/webhooks/tochka';

    private static int $delivery = 0;

    private string $lastJwt = '';

    private int $lastHttp = 0;

    /** Подменяет ключ проверки подписи тестовой парой. */
    private function useTestKey(): void
    {
        config(['services.tochka.webhook_public_key' => TochkaWebhookTest::TEST_JWK]);
    }

    /** Подписанное событие; тело каждого события уникально → свой event_hash. */
    private function sign(array $payload): string
    {
        return JWT::encode($payload + ['delivery' => ++self::$delivery], TochkaWebhookTest::TEST_PRIVATE_PEM, 'RS256');
    }

    /** Доставка JWT в вебхук; код ответа запоминается для протокола. */
    private function postJwt(string $jwt)
    {
        $this->lastJwt = $jwt;
        $response = $this->call('POST', self::WEBHOOK_ROUTE, [], [], [], ['CONTENT_TYPE' => 'application/jwt'], $jwt);
        $this->lastHttp = $response->getStatusCode();

        return $response;
    }

    /** Один шаг протокола: любая строка с именем последовательности и шага. */
    private function log(string $sequence, string $step, array $row): void
    {
        $path = getenv('H9172_LEDGER_PATH');
        if (! is_string($path) || $path === '') {
            return;
        }

        file_put_contents($path, json_encode(['sequence' => $sequence, 'step' => $step] + $row, JSON_UNESCAPED_UNICODE).PHP_EOL, FILE_APPEND);
    }

    /** Страж выдачи №1: письма студенту, которые шлёт оплата. */
    private function mailsSent(): int
    {
        return Mail::sent(CourseWelcomeMail::class)->count()
            + Mail::sent(PurchaseConfirmationMail::class)->count()
            + Mail::sent(StudentWelcomeMail::class)->count();
    }

    /**
     * Детектор двойной выдачи на шаге повтора: после повтора не должно быть
     * новых писем, аудита, записей на курс; повторный вход в paid при уже
     * выданном доступе и сбой 5xx на повторе — тоже признак повторного гранта.
     * Связь group_user идемпотентна (syncWithoutDetaching) и стражем не является.
     *
     * @return array{double_grant: bool, mails_delta: int, audits_delta: int, enrollments_delta: int, reentered_paid: bool}
     */
    private function replayVerdict(array $beforeReplay, array $afterReplay): array
    {
        $mails = $afterReplay['mails'] - $beforeReplay['mails'];
        $audits = $afterReplay['audits'] - $beforeReplay['audits'];
        $enrollments = $afterReplay['enrollments'] - $beforeReplay['enrollments'];
        $reentered = ! in_array($beforeReplay['status'], Payment::PAID_STATUSES, true)
            && $beforeReplay['access']
            && in_array($afterReplay['status'], Payment::PAID_STATUSES, true);

        return [
            'double_grant' => $mails > 0 || $audits > 0 || $enrollments > 0 || $reentered || $afterReplay['http'] >= 500,
            'mails_delta' => $mails,
            'audits_delta' => $audits,
            'enrollments_delta' => $enrollments,
            'reentered_paid' => $reentered,
        ];
    }

    private function explain(array $verdict): string
    {
        return "mails_delta={$verdict['mails_delta']} audits_delta={$verdict['audits_delta']}"
            ." enrollments_delta={$verdict['enrollments_delta']} reentered_paid="
            .($verdict['reentered_paid'] ? 'yes' : 'no');
    }
}
