<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GeneralSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;
use Throwable;

class PasswordResetController extends Controller
{
    public function requestLink(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $email = strtolower(trim($data['email']));
        $token = bin2hex(random_bytes(32));

        $sentTo = DB::transaction(function () use ($email, $token) {
            $user = User::where('email', $email)->lockForUpdate()->first();
            if (! $user || ! $user->isPublicUser() || $user->status !== 'active') {
                return null;
            }

            $existing = DB::table('public_password_resets')->where('user_id', $user->id)->first();
            if ($existing && now()->diffInSeconds($existing->created_at, true) < 60) {
                return null;
            }

            DB::table('public_password_resets')->updateOrInsert(
                ['user_id' => $user->id],
                ['token_hash' => hash('sha256', $token), 'created_at' => now()]
            );

            return $user->email;
        });

        if ($sentTo) {
            $base = rtrim(config('app.frontend_url'), '/');
            $link = $base.'/auth#'.http_build_query(['reset_token' => $token, 'email' => $email]);
            try {
                $mailer = GeneralSettings::string('mail_mailer', (string) config('mail.default', 'smtp'));
                $from = trim(GeneralSettings::string('email_from_address', (string) config('mail.from.address', '')));
                $name = GeneralSettings::string('email_from_name', (string) config('mail.from.name', 'Scrapify Auctions'));
                $scheme = GeneralSettings::string('mail_encryption', (string) config('mail.mailers.smtp.scheme', ''));
                if (! GeneralSettings::bool('email_enabled', true) ||
                    (app()->environment('production') && (
                        ! filter_var($from, FILTER_VALIDATE_EMAIL) ||
                        in_array(config("mail.mailers.{$mailer}.transport"), [null, 'log', 'array', 'failover', 'roundrobin'], true)
                    ))) {
                    throw new \RuntimeException('Email delivery is not configured.');
                }
                config([
                    'mail.default' => $mailer,
                    'mail.mailers.smtp.host' => GeneralSettings::string('mail_host', (string) config('mail.mailers.smtp.host', '')),
                    'mail.mailers.smtp.port' => GeneralSettings::int('mail_port', (int) config('mail.mailers.smtp.port', 587)),
                    'mail.mailers.smtp.username' => GeneralSettings::secret('mail_username', config('mail.mailers.smtp.username')),
                    'mail.mailers.smtp.password' => GeneralSettings::secret('mail_password', config('mail.mailers.smtp.password')),
                    'mail.mailers.smtp.scheme' => match (strtolower($scheme)) {
                        'ssl', 'smtps' => 'smtps',
                        'tls', 'smtp', '' => null,
                        default => $scheme,
                    },
                ]);
                Mail::raw("A password reset was requested for your Scrapify Auctions account.\n\n".$link."\n\nThis link expires in 60 minutes. If you did not request it, ignore this email.", function ($message) use ($sentTo, $from, $name) {
                    $message->to($sentTo)->subject('Reset your Scrapify Auctions password');
                    if (filter_var($from, FILTER_VALIDATE_EMAIL)) {
                        $message->from($from, $name);
                    }
                });
            } catch (Throwable $exception) {
                // Avoid exposing account existence or reset links in error responses or logs.
                \Illuminate\Support\Facades\Log::warning('Password reset email delivery failed.');
            }
        }

        return response()->json(['message' => 'If an eligible account exists, a password reset link will be emailed.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
        ]);

        $updated = DB::transaction(function () use ($data) {
            $user = User::where('email', strtolower(trim($data['email'])))->lockForUpdate()->first();
            if (! $user || ! $user->isPublicUser() || $user->status !== 'active') {
                return false;
            }
            $reset = DB::table('public_password_resets')->where('user_id', $user->id)->first();
            if (! $reset || now()->diffInSeconds($reset->created_at, true) >= 3600 ||
                ! hash_equals($reset->token_hash, hash('sha256', $data['token']))) {
                return false;
            }

            $user->update(['password' => $data['password']]);
            $user->tokens()->delete();
            DB::table('public_password_resets')->where('user_id', $user->id)->delete();

            return true;
        });

        if (! $updated) {
            return response()->json(['message' => 'This reset link is invalid or expired. Request a new one.'], 422);
        }

        return response()->json(['message' => 'Password reset successfully. Please sign in.']);
    }
}
