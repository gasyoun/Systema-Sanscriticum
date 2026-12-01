<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Membership\ClubEntitlement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class MetodichkaController extends Controller
{
    public function __invoke(Request $request, ClubEntitlement $entitlement): View
    {
        abort_unless($entitlement->allows($request->user(), 'metodichki'), 403);

        return view('dvaram.metodichki');
    }
}
