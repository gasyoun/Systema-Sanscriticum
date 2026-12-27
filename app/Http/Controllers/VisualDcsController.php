<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ExternalLearningProgress;
use App\Services\Learning\ExternalLearningCatalog;
use App\Services\Learning\ExternalLearningProgressService;
use App\Support\VisualDcsEntitlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * H2482 — native VisualDCS verb / nominal / concordance→passage surfaces.
 *
 * Each surface has its own OFF-by-default flag. A single flag off 404s that
 * surface only. Preview is public and bounded; attested-tier + writes need
 * an existing access-granting payment (or admin).
 */
class VisualDcsController extends Controller
{
    public function __construct(
        private readonly ExternalLearningCatalog $catalog,
        private readonly ExternalLearningProgressService $progress,
    ) {}

    public function preview(string $surface): View
    {
        $this->assertSurface($surface);

        return view('student.visualdcs.preview', [
            'surface' => $surface,
            'items' => $this->catalog->list($surface, previewOnly: true, includeAttested: false),
            'state' => VisualDcsEntitlement::PREVIEW,
            'release' => $this->catalog->promoted(),
        ]);
    }

    public function hub(Request $request): View
    {
        $user = $request->user();
        $surfaces = [];
        foreach ((array) config('visualdcs.surfaces', []) as $surface) {
            if (! $this->flagOn($surface)) {
                continue;
            }
            $surfaces[$surface] = [
                'enabled' => true,
                'count' => $this->visibleCount($surface, $user),
            ];
        }

        return view('student.visualdcs.hub', [
            'surfaces' => $surfaces,
            'state' => VisualDcsEntitlement::matrixState($user),
            'release' => $this->catalog->promoted(),
        ]);
    }

    public function index(Request $request, string $surface): View
    {
        $this->assertSurface($surface);
        $user = $request->user();

        $page = max(1, (int) $request->query('page', 1));
        $q = trim((string) $request->query('q', ''));
        $pack = $this->visiblePage($surface, $user, $page, $q !== '' ? $q : null);

        return view('student.visualdcs.index', [
            'surface' => $surface,
            'items' => $pack['items'],
            'total' => $pack['total'],
            'page' => $pack['page'],
            'perPage' => $pack['perPage'],
            'q' => $q,
            'state' => VisualDcsEntitlement::matrixState($user),
            'progressById' => $this->progressMap($user, $surface, array_column($pack['items'], 'id')),
            'release' => $this->catalog->promoted(),
        ]);
    }

    public function show(Request $request, string $surface, string $id): View
    {
        $this->assertSurface($surface);
        $user = $request->user();
        $item = $this->catalog->find($this->decodeId($id));
        abort_if($item === null || ($item['surface'] ?? null) !== $surface, 404);
        abort_if(! $this->maySee($item, $user), 404);

        $progress = null;
        if ($user && VisualDcsEntitlement::hasFullAccess($user)) {
            $this->progress->upsert(
                $user,
                (string) $item['id'],
                ExternalLearningProgress::STATUS_STARTED,
                null,
                ['source' => 'show'],
                $request,
            );
            $progress = collect($this->progress->forUser($user, $surface))
                ->first(fn ($row) => $row->object_id === $item['id']);
        }

        return view('student.visualdcs.show', [
            'surface' => $surface,
            'item' => $item,
            'state' => VisualDcsEntitlement::matrixState($user),
            'progress' => $progress,
            'canWrite' => $user && VisualDcsEntitlement::hasFullAccess($user),
            'returnQuery' => $this->returnListQuery($request),
        ]);
    }

    public function storeProgress(Request $request, string $surface, string $id): RedirectResponse
    {
        $this->assertSurface($surface);
        $user = $request->user();
        abort_unless($user && VisualDcsEntitlement::hasFullAccess($user), 404);

        $item = $this->catalog->find($this->decodeId($id));
        abort_if($item === null || ($item['surface'] ?? null) !== $surface, 404);
        abort_if(! $this->maySee($item, $user), 404);

        $data = $request->validate([
            'status' => 'required|in:started,completed,mastered',
            'score' => 'nullable|integer|min:0|max:100',
        ]);

        $this->progress->upsert(
            $user,
            (string) $item['id'],
            (string) $data['status'],
            isset($data['score']) ? (int) $data['score'] : null,
            ['source' => 'form'],
            $request,
        );

        return redirect()
            ->route('student.visualdcs.show', ['surface' => $surface, 'id' => $id, ...$this->returnListQuery($request)])
            ->with('success', 'Прогресс сохранён.');
    }

    /** @return array{q: ?string, page: ?int} */
    private function returnListQuery(Request $request): array
    {
        $query = $request->query('q');
        $q = is_string($query) ? trim($query) : '';
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);

        return [
            'q' => $q !== '' ? $q : null,
            'page' => $page !== false ? $page : null,
        ];
    }

    private function assertSurface(string $surface): void
    {
        abort_unless(in_array($surface, (array) config('visualdcs.surfaces', []), true), 404);
        abort_unless($this->flagOn($surface), 404);
    }

    private function flagOn(string $surface): bool
    {
        $flag = (string) (config('visualdcs.flag_by_surface.'.$surface) ?? '');

        return $flag !== '' && (bool) config('features.'.$flag, false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function visibleItems(string $surface, $user): array
    {
        $full = VisualDcsEntitlement::hasFullAccess($user);

        return $this->catalog->list(
            $surface,
            previewOnly: ! $full,
            includeAttested: VisualDcsEntitlement::canSeeAttested($user),
        );
    }

    private function visibleCount(string $surface, $user): int
    {
        $full = VisualDcsEntitlement::hasFullAccess($user);

        return $this->catalog->count(
            $surface,
            previewOnly: ! $full,
            includeAttested: VisualDcsEntitlement::canSeeAttested($user),
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    private function visiblePage(string $surface, $user, int $page, ?string $q): array
    {
        $full = VisualDcsEntitlement::hasFullAccess($user);

        return $this->catalog->page(
            $surface,
            previewOnly: ! $full,
            includeAttested: VisualDcsEntitlement::canSeeAttested($user),
            page: $page,
            q: $q,
        );
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function maySee(array $item, $user): bool
    {
        $tier = (string) ($item['tier'] ?? 'attested');
        if ($tier === 'full') {
            return true;
        }

        return VisualDcsEntitlement::canSeeAttested($user);
    }

    /**
     * @param  list<string>  $objectIds
     * @return array<string, ExternalLearningProgress>
     */
    private function progressMap($user, string $surface, array $objectIds): array
    {
        if (! $user) {
            return [];
        }

        return $this->progress->forVisibleIds($user, $surface, $objectIds);
    }

    private function decodeId(string $id): string
    {
        return rawurldecode($id);
    }
}
