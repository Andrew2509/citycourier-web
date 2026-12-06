<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Payout\Services\DestinationService;
use App\Modules\Wallet\Models\PayoutDestination;
use App\Services\AccountSecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CustomerDestinationController extends Controller
{
    public function __construct(
        private readonly DestinationService $destinationService,
        private readonly ?AccountSecurityService $accountSecurity = null
    ) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->destinationService->listDestinations($request->user(), 'customer');

        return response()->json([
            'success' => true,
            'message' => 'Daftar rekening/e-wallet tujuan berhasil dimuat.',
            'data' => [
                'items' => $items->map(fn (PayoutDestination $d) => $d->toApiArray()),
                'supported_channels' => $this->destinationService->supportedChannels(),
            ],
        ]);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $security = $this->accountSecurity ?? app(AccountSecurityService::class);
        $res = $security->requestPinResetOtp($request->user(), $request);

        return response()->json([
            'success' => (bool) ($res['ok'] ?? false),
            'error_code' => $res['code'] ?? null,
            'message' => $res['message'] ?? 'Permintaan OTP diproses.',
            'retry_after' => $res['retry_after'] ?? null,
        ], (int) ($res['status_code'] ?? ($res['ok'] ? 200 : 422)));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'destination_type' => ['required', 'string', 'in:bank,ewallet'],
            'channel_code' => ['required', 'string', 'max:64'],
            'channel_name' => ['nullable', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'min:6', 'max:40'],
            'account_holder_name' => ['required', 'string', 'min:2', 'max:150'],
            'is_default' => ['nullable', 'boolean'],
            'otp_code' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ]);

        if ($otpError = $this->enforceOtpIfRequired($request, (string) ($validated['otp_code'] ?? ''))) {
            return $otpError;
        }

        try {
            $dest = $this->destinationService->addDestination($request->user(), 'customer', $validated);
            ($this->accountSecurity ?? app(AccountSecurityService::class))->logEvent(
                $request->user(),
                'payout_destination_added',
                'Tujuan Penarikan Ditambahkan',
                "Rekening/e-wallet tujuan {$dest->channel_name} ({$dest->account_number_masked}) ditambahkan.",
                $request,
                'success',
                ['destination_id' => $dest->id, 'channel_code' => $dest->channel_code]
            );

            return response()->json([
                'success' => true,
                'message' => 'Rekening/e-wallet tujuan berhasil ditambahkan.',
                'data' => $dest->toApiArray(),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error_code' => 'VALIDATION_ERROR',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $destination = PayoutDestination::where('user_id', $request->user()->id)
            ->where('owner_type', 'customer')
            ->findOrFail($id);

        $validated = $request->validate([
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'account_holder_name' => ['nullable', 'string', 'min:2', 'max:150'],
            'otp_code' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ]);

        if ($otpError = $this->enforceOtpIfRequired($request, (string) ($validated['otp_code'] ?? ''))) {
            return $otpError;
        }

        $updated = $this->destinationService->updateDestination($destination, $request->user(), $validated);
        ($this->accountSecurity ?? app(AccountSecurityService::class))->logEvent(
            $request->user(),
            'payout_destination_updated',
            'Tujuan Penarikan Diperbarui',
            "Pengaturan tujuan penarikan {$updated->channel_name} ({$updated->account_number_masked}) diperbarui.",
            $request,
            'success',
            ['destination_id' => $updated->id, 'channel_code' => $updated->channel_code]
        );

        return response()->json([
            'success' => true,
            'message' => 'Rekening/e-wallet tujuan berhasil diperbarui.',
            'data' => $updated->toApiArray(),
        ]);
    }

    private function enforceOtpIfRequired(Request $request, string $otpCode): ?JsonResponse
    {
        $required = (bool) config('payment_wallet.customer_destination_require_otp', false);
        if (! $required && $otpCode === '') {
            return null;
        }

        if ($otpCode === '') {
            return response()->json([
                'success' => false,
                'error_code' => 'OTP_REQUIRED',
                'message' => 'Masukkan kode OTP 6 digit untuk mengubah tujuan penarikan.',
            ], 422);
        }

        $security = $this->accountSecurity ?? app(AccountSecurityService::class);
        $check = $security->verifySecurityOtp($request->user(), $otpCode);
        if (! ($check['ok'] ?? false)) {
            return response()->json([
                'success' => false,
                'error_code' => $check['code'] ?? 'OTP_INVALID',
                'message' => $check['message'] ?? 'Kode OTP tidak valid.',
                'attempts_left' => $check['attempts_left'] ?? null,
            ], (int) ($check['status_code'] ?? 422));
        }

        return null;
    }

    public function inquire(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'destination_type' => ['required', 'string', 'in:bank,ewallet'],
            'channel_code' => ['required', 'string', 'max:64'],
            'account_number' => ['required', 'string', 'min:6', 'max:40'],
        ]);

        try {
            $result = $this->destinationService->inquireDestination($request->user(), $validated);

            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Hasil pengecekan rekening dimuat.',
                'data' => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error_code' => 'VALIDATION_ERROR',
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
