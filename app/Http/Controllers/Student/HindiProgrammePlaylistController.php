<?php

declare(strict_types=1);

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Services\HindiAttachmentDrills;
use App\Services\HindiDictionaryDrills;
use App\Services\HindiProgrammePlaylist;
use App\Services\HindiTgCuratedPractice;
use App\Services\HindiTranscriptDrills;
use App\Support\HindiMySrsDeck;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * H2441 — classic-cabinet Hindi programme playlist.
 *
 * Independent of CABINET_HYBRID. Flag OFF → 404.
 */
class HindiProgrammePlaylistController extends Controller
{
    public function hindi(Request $request, HindiProgrammePlaylist $playlist, HindiTranscriptDrills $drills, HindiAttachmentDrills $attachments, HindiTgCuratedPractice $tgPractice, HindiDictionaryDrills $dictDrills): View
    {
        abort_unless($playlist->enabled(), 404);

        $user = $request->user();
        abort_unless($user !== null, 403);

        $items = $playlist->itemsFor($user);
        $teacherPreview = $playlist->teachesHindi($user);
        $srsOn = HindiMySrsDeck::enabled() || $teacherPreview;
        $tgOn = $tgPractice->enabled() || $teacherPreview;
        $dictOn = $dictDrills->enabled() || $teacherPreview;
        $drillsOn = $drills->enabled() || $teacherPreview;
        $attachmentsOn = $attachments->enabled() || $teacherPreview;
        if ($drillsOn || $attachmentsOn || $srsOn) {
            $items = $items->map(function (array $row) use ($drills, $attachments, $drillsOn, $attachmentsOn, $srsOn, $teacherPreview): array {
                $lesson = $row['lesson'];
                $hasTranscript = ($drillsOn || $srsOn) && $drills->hasItems($lesson, $teacherPreview);
                $hasAttachmentItems = ($attachmentsOn || $srsOn) && $attachments->hasItems($lesson);
                $hasAttachmentPractice = $attachmentsOn && ($hasAttachmentItems || $attachments->handoutsFor($lesson) !== []);
                $row['has_drills'] = ($drillsOn && $hasTranscript)
                    || ($attachmentsOn && $hasAttachmentPractice);
                $row['drills_url'] = $row['has_drills']
                    ? route('student.lesson.drills', [$row['course']->slug, $lesson->id])
                    : null;
                $row['has_srs_items'] = $srsOn && ($hasTranscript || $hasAttachmentItems);

                return $row;
            });
        }

        return view('student.programme.hindi', [
            'items' => $items,
            'count' => $items->count(),
            'srsDeckEnabled' => $srsOn,
            'tgPracticeEnabled' => $tgOn,
            'dictDrillsEnabled' => $dictOn,
            'hindiTeacherBrief' => $teacherPreview ? HindiProgrammePlaylist::TEACHER_BRIEF_URL : null,
            'hindiAgentDrillsReviewUrl' => $teacherPreview ? url('/admin/hindi-agent-drills') : null,
            'youtubeAsrReview' => $teacherPreview ? $drills->youtubeNova3ReviewRows($user) : [],
        ]);
    }
}
