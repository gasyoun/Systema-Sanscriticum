<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Prana\PranaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PranaTransferController extends Controller
{
    public const RECIPIENT_UNAVAILABLE = 'Не удалось отправить прану. Проверьте адрес и сумму.';

    /** Подарить прану другому студенту по email. */
    public function transfer(Request $request, PranaService $prana): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        $from = $request->user();
        $amount = (int) $data['amount'];

        // Сначала отказ по балансу и общему лимиту отправителя: иначе ответ
        // «email не найден» отличался бы от отказа по уже существующему адресу.
        try {
            $prana->assertSenderCanTransfer($from, $amount);
        } catch (\RuntimeException $e) {
            return back()->with('prana_error', $e->getMessage());
        }

        $to = User::where('email', User::normalizeEmail($data['email']))->first();
        if (! $to) {
            return back()->with('prana_error', self::RECIPIENT_UNAVAILABLE);
        }

        try {
            $prana->transfer($from, $to, $amount);
        } catch (\RuntimeException $e) {
            return back()->with('prana_error', $e->getMessage());
        }

        return back()->with('prana_status', 'Прана отправлена.');
    }
}
