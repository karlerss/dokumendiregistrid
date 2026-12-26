<?php

namespace App\Http\Controllers;

use App\Support\PortalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PortalAccessController extends Controller
{
    public function show(PortalAccess $access): View
    {
        return view('portal-access', ['open' => $access->isOpen()]);
    }

    public function update(Request $request, PortalAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'state' => 'required|in:open,closed',
            'confirmation' => 'required_if:state,open|nullable|in:AVA',
        ]);

        $access->setOpen($data['state'] === 'open');

        return redirect()->route('portal.access')->with('saved', true);
    }
}
