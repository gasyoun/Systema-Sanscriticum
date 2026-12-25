<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreTrialRequest;
use App\Models\Course;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\User;
use App\Services\AttributionService;
use App\Services\Consent\ConsentRecorder;
use App\Services\Crm\TrialBookingService;
use App\Services\Membership\PrivateArchiveEligibility;
use App\Services\Payments\TochkaPaymentService;
use App\Support\CoursePurchaseGate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Покупка пробного занятия с витрины. Зеркало DepositController: создаём
 * Payment(tariff='trial'), уводим в Точку; на paid-вебхуке Payment::processTrial
 * открывает доступ к одному уроку (course->trial_lesson_id) через LessonAccessGrant.
 */
final class TrialController extends Controller
{
    public function create(StoreTrialRequest $request, Course $course, TochkaPaymentService $tochka): RedirectResponse
    {
        // Пробное продаётся с той же страницы курса, что и бронь. Скрытый курс
        // и закрытый архив витрина не показывает — прямой POST тоже закрыт.
        abort_unless($course->is_visible, 404, 'Курс не найден');
        abort_if(
            (bool) config('features.membership_private_archives', false)
            && in_array($course->slug, PrivateArchiveEligibility::privateOfferSlugs(), true),
            404,
            'Курс не найден'
        );

        $amount = (float) $course->trial_price;

        // Пробное доступно, только если задана цена И выбрано живое занятие расписания
        // (из него берётся дата и Zoom). trial_lesson_id (заготовку) поддерживает курс сам.
        abort_unless(
            $amount > 0 && $course->trial_schedule_id,
            403,
            'Пробное занятие для этого курса сейчас недоступно.'
        );
        CoursePurchaseGate::abortUnlessCourse($course);

        // Резолв пользователя — вне транзакции (может бросить ValidationException).
        $user = $this->resolveUser($request);

        $payment = DB::transaction(function () use ($user, $course, $amount): Payment {
            // Lead-матчинг по email — converted_at ставится только на paid-вебхуке.
            $lead = Lead::where('email', $user->email)
                ->whereNull('converted_at')
                ->latest()
                ->first();

            return Payment::create([
                'user_id' => $user->id,
                'lead_id' => $lead?->id,
                'course_id' => $course->id,
                'amount' => $amount,
                'tariff' => 'trial',
                'status' => 'pending',
                'start_block' => null,
                'end_block' => null,
            ]);
        });

        // H4818 (R2609-01): F2 placement-quiz результат из сессии (квиз пройден
        // на отдельном шаге ДО этой формы) -> Deal.placement_rung. Deal-only,
        // после коммита платёжной транзакции, платёж/Точку не трогает. Флаг OFF
        // (по умолчанию) или пустая сессия -> блок no-op, поведение не меняется.
        if (config('features.f2_placement_quiz') && session()->has('placement_rung')) {
            $trialBooking = app(TrialBookingService::class);
            $deal = $trialBooking->tagPaidPayment($payment);
            if ($deal !== null) {
                $trialBooking->recordPlacementRung($deal, session('placement_rung'));
            }
        }

        // Purpose должен включать «Заказ №{id}» — иначе вебхук Tochka не найдёт платёж.
        $purpose = 'Заказ №'.$payment->id.' | Пробное занятие курса «'.$course->title.'»';

        try {
            // Обычная продажа услуги (не предоплата): paymentMethod/paymentObject по умолчанию.
            $response = $tochka->createPaymentWithReceipt(
                user: $user,
                amount: $amount,
                purpose: $purpose,
                itemName: 'Пробное занятие «'.$course->title.'»',
                payment: $payment,
            );
        } catch (ConnectionException $e) {
            $payment->update(['status' => 'failed']);

            Log::error('Tochka недоступна (trial)', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Сервис оплаты временно недоступен. Попробуйте позже.');
        }

        if ($response->successful() && isset($response['Data']['paymentLink'])) {
            $payment->update(['transaction_id' => $response['Data']['paymentLinkId']]);

            return redirect()->away($response['Data']['paymentLink']);
        }

        $payment->update(['status' => 'failed']);

        Log::error('Ошибка Точка Эквайринг (trial)', [
            'payment_id' => $payment->id,
            'status' => $response->status(),
        ]);

        return back()->with('error', 'Сервис оплаты временно недоступен. Попробуйте позже.');
    }

    /**
     * Залогиненный — текущий. Гость с НОВЫМ email — создаём аккаунт и логиним.
     * Гость с СУЩЕСТВУЮЩИМ email — отказ (защита от account takeover, как в брони).
     */
    private function resolveUser(StoreTrialRequest $request): User
    {
        if (auth()->check()) {
            return auth()->user();
        }

        $existing = User::where('email', User::normalizeEmail($request->input('email')))->first();
        if ($existing) {
            // Тот же bag, что у StoreTrialRequest — иначе модалка на витрине не
            // распознает ошибку и страница «тихо перезагрузится» без сообщения.
            $exception = ValidationException::withMessages([
                'email' => 'У вас уже есть аккаунт с этим email. Войдите в личный кабинет — и оформите пробное оттуда.',
            ]);
            $exception->errorBag = 'trial';

            throw $exception;
        }

        // Склейка ФИО+город прямо в name: «Фамилия Имя, Город» — как на чекауте.
        $fullName = trim($request->input('surname').' '.$request->input('name'));
        $city = trim((string) $request->input('city'));
        if ($city !== '') {
            $fullName .= ', '.$city;
        }

        $user = User::create([
            'email' => $request->input('email'),
            'name' => $fullName,
            // Поле «Имя» формы — точное имя для обращения, без угадывания по ФИО.
            'greeting_name' => mb_substr(trim((string) $request->input('name')), 0, 60) ?: null,
            'password' => Hash::make(Str::random(12)),
            'wants_email_announcements' => $request->boolean('wants_announcements'),
            // Новый аккаунт = opt-in по той же галочке согласия на рассылку (152-ФЗ).
            'wants_messenger_announcements' => $request->boolean('wants_announcements'),
        ]);
        app(ConsentRecorder::class)->fromForm($request, 'trial', $user, null, null, 'wants_announcements');

        $attribution = app(AttributionService::class);
        $attribution->applyToNewUser($user);
        if ($request->filled('signup_source')) {
            $attribution->applySignupSource($user, $request->input('signup_source'));
        }

        auth()->login($user);

        return $user;
    }
}
