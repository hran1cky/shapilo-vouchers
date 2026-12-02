<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\RedeemVoucherAction;
use App\Actions\RefundVoucherAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\RedeemVoucherRequest;
use App\Http\Requests\RefundVoucherRequest;
use Illuminate\Http\JsonResponse;

final class PosVoucherController extends Controller
{
    public function redeem(RedeemVoucherRequest $request, RedeemVoucherAction $action): JsonResponse
    {
        $result = $action->execute(
            $request->shop(),
            $request->validatedString('code'),
            $request->validatedString('order_number'),
            $request->amountCents(),
        );

        return response()->json(['data' => $result->toArray()]);
    }

    public function refund(RefundVoucherRequest $request, RefundVoucherAction $action): JsonResponse
    {
        $note = $request->validated('note');
        $reference = $request->validated('reference');

        $result = $action->execute(
            $request->shop(),
            $request->validatedString('code'),
            $request->validatedString('order_number'),
            $request->amountCents(),
            is_string($note) ? $note : null,
            is_string($reference) && $reference !== '' ? $reference : null,
        );

        return response()->json(['data' => $result->toArray()]);
    }
}
