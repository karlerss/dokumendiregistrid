<?php

namespace App\Http\Controllers;

use App\Models\File;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class FileSessionController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex'];

    // Only the portal sees the Laravel cookie. The browser passes a short-lived
    // grant to the file host in a POST body, never in a shareable file URL.
    public function grant(Request $request): Response
    {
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
        $guard = Auth::guard('web');
        $userId = $session->get($guard->getName());
        $user = $userId ? $guard->getProvider()->retrieveById($userId) : null;
        if (!$user?->can('access-portal')) {
            return $denied;
        }

        // The worker serves the public bucket. Readers must also match a
        // visible document's current download, including after redaction.
        $reviewer = $user->can('view-compliance');
        if (!$exchange && !$reviewer && !$this->visibleFile($request)) {
            return $denied;
        }

        $headers = self::HEADERS + ['X-Portal-Access' => $reviewer ? 'admin' : 'reader'];
        if ($exchange) {
            $headers['X-File-Session'] = Crypt::encryptString('file-session:'.$id);
            $headers['X-File-Lifetime'] = (string) (60 * config('session.lifetime'));
        }

        return response()->noContent(204, $headers);
    }

    private function visibleFile(Request $request): bool
    {
        $rawId = $request->header('X-File-Id', '');
        $id = (int) $rawId;
        $key = rawurldecode($request->header('X-File-Key', ''));
        // Approved replacements retain their negative, JavaScript-safe IDs.
        if ((string) $id !== $rawId || $id === 0 || $id < -9_007_199_254_740_991 || $key === '') {
            return false;
        }

        return File::whereKey($id)
            ->whereHas('document', fn ($query) => $query->visible()->whereNull('removed_at'))
            ->whereRaw('CASE WHEN original_withheld THEN redacted_location ELSE location END = ?', [$key])
            ->exists();
    }
}
