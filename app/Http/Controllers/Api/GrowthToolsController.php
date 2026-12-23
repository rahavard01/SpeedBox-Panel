<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;

final class GrowthToolsController
{
    private function actor(Request $request): array
    {
        $owner = UserBotSettingsController::resolveOwner($request);
        abort_unless($owner['id'] == $request->user()->id && in_array((int) $request->user()->role, [1, 2]), 403);

        return [$owner['id'], $owner['type'] === 'admin'];
    }

    public function options(Request $request)
    {
        [$id,$admin] = $this->actor($request);

        return ['kinds' => [], 'admin' => $admin];
    }

    public function show()
    {
        abort(404);
    }

    public function save()
    {
        abort(404);
    }
}
