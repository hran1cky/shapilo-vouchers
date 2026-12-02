<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\Voucher\VoucherNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Requests\VoucherLookupRequest;
use App\Models\Shop;
use App\Models\Voucher;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

final class VoucherLookupController extends Controller
{
    public function show(Shop $shop): View
    {
        $flashed = session('lookup_code');
        $code = is_string($flashed) ? $flashed : null;
        $voucher = null;
        $notFound = false;

        if ($code !== null) {
            try {
                $voucher = Voucher::findForShopOrFail($shop, $code);
            } catch (VoucherNotFoundException) {
                $notFound = true;
            }
        }

        return view('voucher.lookup', compact('shop', 'code', 'voucher', 'notFound'));
    }

    /**
     * POST + redirect (PRG): kód poukážky je v podstate „heslo k peniazom", preto
     * nepatrí do URL (história prehliadača, access logy, Referer hlavička).
     */
    public function lookup(VoucherLookupRequest $request, Shop $shop): RedirectResponse
    {
        return redirect()
            ->route('voucher.lookup', $shop)
            ->with('lookup_code', $request->validated('code'));
    }
}
