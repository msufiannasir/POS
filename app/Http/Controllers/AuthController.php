<?php
namespace App\Http\Controllers;

use App\Http\Controllers\BaseController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends BaseController
{

    //--------------- Function Login ----------------\\

    public function getAccessToken(Request $request)
    {
        $request->validate([
            'email' => 'required',
            'password' => 'required',
        ]);

        $credentials = request(['email', 'password']);

        if (Auth::attempt($credentials)) {
            $userStatus = Auth::User()->statut;
            if ($userStatus === 0) {
                return response()->json([
                    'message' => 'This user not active',
                    'status' => 'NotActive',
                ]);
            }

        } else {
            return response()->json([
                'message' => 'Incorrect Login',
                'status' => false,
            ]);
        }

        $user = auth()->user();

        // Safety net: the DB is clearly up now (we just authenticated), so drain any sales/
        // purchases that were spooled to disk while it was down. Best-effort and scoped to
        // this user's company — must never slow down or break login, hence the guard + catch.
        try {
            if (\App\Support\OfflineSpool::hasPending()) {
                $cid = $user->company_id ?? null;
                \Artisan::call('offline:replay', $cid ? ['--company' => $cid] : []);
            }
        } catch (\Throwable $e) {
            // ignore — replay also runs on the scheduler
        }

        $tokenResult = $user->createToken('Access Token');
        $token = $tokenResult->token;
        // SECURITY: the SPA only checks for the PRESENCE of this cookie
        // (VueCookies.isKey), never its value — the real API credential is the
        // HttpOnly `laravel_token` cookie. Store a non-secret marker here instead
        // of the raw access token (previously any XSS could read it).
        $this->setCookie('Stocky_token', '1');

        return response()->json([
            'Stocky_token' => $tokenResult->accessToken,
            'username' => Auth::User()->username,
            'status' => true,
        ]);
    }

    //--------------- Function Logout ----------------\\

    public function logout()
    {
        if (Auth::check()) {
            $user = Auth::user()->token();
            $user->revoke();
            $this->destroyCookie('Stocky_token');
            return response()->json('success');
        }

    }

}
