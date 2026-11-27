<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\VerifyResetCodeRequest;
use App\Mail\PasswordResetOtpMail;
use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;


class AuthController extends Controller
{
    public function register(RegisterRequest $request)
    {
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password,
            'role' => 'customer',
        ]);

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'message' => 'User registered successfully',
            'data' => ['user' => $user, 'token' => $token],
        ], Response::HTTP_CREATED);
    }

    public function login(LoginRequest $request)
    {
        $user = User::where('email', $request->email)->first();
        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'message' => 'User logged in successfully',
            'data' => ['user' => $user, 'token' => $token],
        ], Response::HTTP_OK);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'User logged out successfully',
        ], Response::HTTP_OK);
    }

    private function sendPasswordResetOtp(string $email): void
    {
        PasswordResetCode::where('email', $email)->delete();

        $plainCode = (string) random_int(100000, 999999);

        PasswordResetCode::create([
            'email' => $email,
            'code' => Hash::make($plainCode),
            'expires_at' => now()->addMinutes(15),
        ]);

        Mail::to($email)->send(new PasswordResetOtpMail($plainCode));
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->sendPasswordResetOtp($request->validated('email'));

        return response()->json([
            'message' => 'A 6-digit verification code has been sent to your email.',
        ]);
    }

    public function verifyPasswordResetOtp(string $email, string $code): void
    {
        $record = PasswordResetCode::where('email', $email)->first();

        if (!$record || !Hash::check($code, $record->code)) {
            throw ValidationException::withMessages([
                'code' => ['The provided verification code is invalid.'],
            ]);
        }

        if ($record->expires_at->isPast()) {
            $record->delete();

            throw ValidationException::withMessages([
                'code' => ['The verification code has expired. Please request a new one.'],
            ]);
        }
    }

    public function verifyResetCode(VerifyResetCodeRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $this->verifyPasswordResetOtp(
            $validated['email'],
            $validated['code']
        );

        return response()->json([
            'message' => 'Verification code is valid. You may now reset your password.',
        ]);
    }

    public function resetPasswordService(string $email, string $code, string $newPassword): void
    {
        $this->verifyPasswordResetOtp($email, $code);

        DB::transaction(function () use ($email, $newPassword) {
            $user = User::where('email', $email)->firstOrFail();

            $user->update([
                'password' => Hash::make($newPassword),
            ]);

            $user->tokens()->delete();

            PasswordResetCode::where('email', $email)->delete();
        });
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $this->resetPasswordService(
            $validated['email'],
            $validated['code'],
            $validated['password']
        );

        return response()->json([
            'message' => 'Password has been reset successfully. Please log in with your new password.',
        ]);
    }

    public function profile(Request $request)
    {
        return response()->json([
            'message' => 'User profile',
            'data' => $request->user(),
        ], Response::HTTP_OK);
    }
}
