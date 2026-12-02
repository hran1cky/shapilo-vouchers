<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\BlockVoucherAction;
use App\Actions\CreateVoucherAction;
use App\Actions\UnblockVoucherAction;
use App\Enums\VoucherState;
use App\Http\Controllers\Controller;
use App\Http\Requests\BlockVoucherRequest;
use App\Http\Requests\ListVouchersRequest;
use App\Http\Requests\ShowVoucherRequest;
use App\Http\Requests\StoreVoucherRequest;
use App\Http\Requests\UnblockVoucherRequest;
use App\Http\Resources\VoucherResource;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class MerchantVoucherController extends Controller
{
    /** Zoznam bez histórie (tá je v detaile), najnovšie prvé. */
    public function index(ListVouchersRequest $request): AnonymousResourceCollection
    {
        $vouchers = Voucher::query()
            ->whereBelongsTo($request->shop())
            ->when($request->state(), fn (Builder $q, VoucherState $state) => $q->inState($state))
            ->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return VoucherResource::collection($vouchers);
    }

    public function store(StoreVoucherRequest $request, CreateVoucherAction $action): JsonResponse
    {
        $voucher = $action->execute(
            $request->shop(),
            $request->amountCents(),
            $request->expiresAt(),
            $request->customCode(),
        );

        return VoucherResource::make($voucher->load('transactions'))
            ->response()
            ->setStatusCode(201);
    }

    public function show(ShowVoucherRequest $request, string $code): VoucherResource
    {
        $voucher = Voucher::findForShopOrFail($request->shop(), $code);

        return VoucherResource::make($voucher->load('transactions'));
    }

    public function block(BlockVoucherRequest $request, string $code, BlockVoucherAction $action): VoucherResource
    {
        $reason = $request->validated('reason');
        $voucher = $action->execute($request->shop(), $code, is_string($reason) ? $reason : null);

        return VoucherResource::make($voucher->load('transactions'));
    }

    public function unblock(UnblockVoucherRequest $request, string $code, UnblockVoucherAction $action): VoucherResource
    {
        $voucher = $action->execute($request->shop(), $code);

        return VoucherResource::make($voucher->load('transactions'));
    }
}
