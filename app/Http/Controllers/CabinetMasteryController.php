<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CabinetMasteryAttempt;
use App\Support\CabinetMastery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * H3215 — внутренний тест кабинета для студента (/dvaram/proverka).
 */
class CabinetMasteryController extends Controller
{
    private const RESULT_SESSION_KEY = 'cabinet_mastery.student.latest_result';

    public function show(Request $request): View
    {
        $user = $request->user();
        $audience = CabinetMastery::AUDIENCE_STUDENT;
        $bank = CabinetMastery::bank($audience);

        if ($request->has('attempt')) {
            $attemptId = $request->query('attempt');
            abort_unless(is_string($attemptId) && ctype_digit($attemptId), 404);

            $attempt = CabinetMasteryAttempt::query()
                ->where('user_id', $user->id)
                ->where('audience', $audience)
                ->findOrFail($attemptId);

            $snapshot = $request->session()->get(self::RESULT_SESSION_KEY);
            $hasDetails = is_array($snapshot)
                && ($snapshot['attempt_id'] ?? null) === $attempt->id
                && ($snapshot['user_id'] ?? null) === $user->id;

            return view('student.cabinet-mastery', [
                'bank' => $hasDetails ? $snapshot['bank'] : $bank,
                'questions' => $hasDetails ? $snapshot['questions'] : [],
                'result' => [
                    'score' => $attempt->score,
                    'total' => $attempt->total,
                    'passed' => $attempt->passed,
                    'pass' => $hasDetails ? $snapshot['pass'] : null,
                    'details' => $hasDetails ? $snapshot['details'] : [],
                ],
                'answers' => $hasDetails ? $attempt->answers : [],
            ]);
        }

        return view('student.cabinet-mastery', [
            'bank' => $bank,
            'questions' => CabinetMastery::questionsForDisplay($audience, (int) $user->id),
            'result' => null,
            'answers' => [],
        ]);
    }

    public function submit(Request $request): RedirectResponse
    {
        $user = $request->user();
        $audience = CabinetMastery::AUDIENCE_STUDENT;
        $bank = CabinetMastery::bank($audience);

        $rules = [];
        foreach ($bank['questions'] as $question) {
            $rules['answers.'.$question['id']] = 'required|string';
        }
        $data = $request->validate($rules, ['required' => 'Отметьте вариант.']);

        $answers = $data['answers'];
        $graded = CabinetMastery::grade($audience, $answers);

        $attempt = CabinetMasteryAttempt::create([
            'user_id' => $user->id,
            'audience' => $audience,
            'score' => $graded['score'],
            'total' => $graded['total'],
            'passed' => $graded['passed'],
            'answers' => $answers,
        ]);

        // Keep only the most recent detailed result in the session. Older
        // attempts still have their persisted score; do not regrade them with
        // a possibly changed question bank.
        $request->session()->put(self::RESULT_SESSION_KEY, [
            'attempt_id' => $attempt->id,
            'user_id' => $user->id,
            'bank' => $bank,
            'questions' => CabinetMastery::questionsForDisplay($audience, (int) $user->id),
            'pass' => $graded['pass'],
            'details' => $graded['details'],
        ]);

        return redirect()->route('student.cabinet-mastery', ['attempt' => $attempt->id], 303);
    }
}
