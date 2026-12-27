<?php

namespace App\Http\Controllers;

use App\Domain\Account\NexisMarket;
use Illuminate\Http\Request;

class NexisBridgeController extends Controller
{
    public function store(Request $request, AuthController $auth)
    {
        $data = $request->validate(['code' => 'required|string|max:80']);
        $account = NexisMarket::redeem($data['code']);

        return response()->json(NexisMarket::enter(
            $request,
            $account,
            $auth,
            intent: in_array($account['intent'] ?? null, ['trainer', 'client'], true) ? $account['intent'] : 'client',
        ));
    }
}
