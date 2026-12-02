<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\BlockVoucherAction;
use App\Actions\CreateVoucherAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\BlockVoucherRequest;
use App\Http\Requests\ShowVoucherRequest;
use App\Http\Requests\StoreVoucherRequest;
use App\Http\Resources\VoucherResource;
use App\Models\Voucher;
use Illuminate\Http\JsonResponse;

final class MerchantVoucherController extends Controller
{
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
}
