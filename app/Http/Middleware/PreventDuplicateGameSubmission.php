<?php

namespace App\Http\Middleware;

use App\Models\Robot;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PreventDuplicateGameSubmission
{
    public function handle(Request $request, Closure $next): Response
    {
        // Existing clients without a form token keep their current request contract.
        if (! $request->has('_game_submission')) {
            return $next($request);
        }

        $token = $request->validate(['_game_submission' => ['required', 'uuid']])['_game_submission'];

        return $request->user()->robot->transaction(function (Robot $robot) use ($token, $request, $next): Response {
            $inserted = $robot->getConnection()->table('game_submissions')->insertOrIgnore([
                'robot_id' => $robot->id,
                'token' => strtolower($token),
            ]);

            if ($inserted === 0) {
                return back()->with('error', 'Этот запрос уже обработан.');
            }

            $response = $next($request);
            if ($response->getStatusCode() >= 400) {
                throw new HttpResponseException($response);
            }

            return $response;
        });
    }
}
