<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class FileSessionController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex'];

    // Only the portal sees the Laravel cookie. The browser passes a short-lived
    // grant to the file host in a POST body, never in a shareable file URL.
    public function grant(Request $request): Response
    {
        abort_unless($request->session()->get('is_admin') === true, 403);

        $grant = bin2hex(random_bytes(32));
        Cache::put('file-grant:'.$grant, $request->session()->getId(), 60);

        return response($grant, 200, self::HEADERS + ['Content-Type' => 'text/plain']);
    }

    // Read a fresh copy without saving or extending the portal session, even
    // when the browser sends many concurrent PDF range requests.
    public function verify(Request $request): Response
    {
        $token = $request->bearerToken() ?? '';
        $exchange = $request->isMethod('POST');
        $denied = response('', 451, self::HEADERS);

        if ($exchange) {
            if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
                return $denied;
            }
            $key = 'file-grant:'.$token;
            if (!Cache::has($key)) {
                return $denied;
            }
            // Database cache pull is a read followed by a delete. Only one
            // concurrent exchange may use this grant.
            $id = Cache::lock($key.':exchange', 5)->get(fn () => Cache::pull($key));
        } else {
            try {
                $value = Crypt::decryptString($token);
            } catch (DecryptException) {
                return $denied;
            }
            if (!str_starts_with($value, 'file-session:')) {
                return $denied;
            }
            $id = substr($value, strlen('file-session:'));
        }

        $session = clone app('session')->driver();
        if (!$session->isValidId($id)) {
            return $denied;
        }
        $session->flush();
        $session->setId($id);
        $session->start();
        if ($session->get('is_admin') !== true) {
            return $denied;
        }

        $headers = self::HEADERS + ['X-Portal-Access' => 'admin'];
        if ($exchange) {
            $headers['X-File-Session'] = Crypt::encryptString('file-session:'.$id);
            $headers['X-File-Lifetime'] = (string) (60 * config('session.lifetime'));
        }

        return response()->noContent(204, $headers);
    }
}
