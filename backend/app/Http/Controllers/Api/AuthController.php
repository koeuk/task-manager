<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\FileCleanup;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use App\Notifications\PasswordResetCode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * @group Authentication
 *
 * Register, log in, and manage the authenticated user's account and password.
 */
class AuthController extends Controller
{
    /**
     * Register a new user
     *
     * Creates a `user`-role account and returns an API token. Admin accounts cannot be created here.
     *
     * @unauthenticated
     *
     * @bodyParam name string required The user's full name. Example: Jane Doe
     * @bodyParam email string required A unique email address. Example: jane@example.com
     * @bodyParam password string required At least 8 characters. Example: secret123
     * @bodyParam password_confirmation string required Must match password. Example: secret123
     * @bodyParam phone string Optional phone number. Example: +85512345678
     *
     * @response 201 scenario="Created" {"user": {"id": 1, "name": "Jane Doe", "email": "jane@example.com", "role": "user"}, "token": "1|AbCdEf...", "token_type": "Bearer"}
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|unique:users',
            'password' => ['required', 'confirmed', Password::min(8)],
            'phone' => 'nullable|string|max:20',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'phone' => $validated['phone'] ?? null,
            'role' => 'user',
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
            'token_type' => 'Bearer',
        ], 201);
    }

    /**
     * Sign-in options
     *
     * What the sign-in screen should offer. `googleClientId` is null when Google sign-in is off.
     *
     * @unauthenticated
     *
     * @response 200 {"googleClientId": "1234-abc.apps.googleusercontent.com"}
     */
    public function config()
    {
        return response()->json(['googleClientId' => config('services.google.client_id') ?: null]);
    }

    /**
     * Sign in with Google
     *
     * Takes the ID token from Google's sign-in button. Signs in the account linked to that
     * Google account, or the account with the same email, or creates a new `user` account.
     *
     * @unauthenticated
     *
     * @bodyParam credential string required The ID token Google returned. Example: eyJhbGciOi...
     *
     * @response 200 {"user": {"id": 1, "name": "Jane Doe", "email": "jane@gmail.com", "role": "user"}, "token": "1|AbCdEf...", "token_type": "Bearer", "created": false}
     * @response 401 {"message": "Google sign-in failed. Please try again."}
     */
    public function google(Request $request)
    {
        $data = $request->validate(['credential' => 'required|string|max:4096']);
        $clientId = config('services.google.client_id');
        abort_unless($clientId, 503, 'Google sign-in is not set up.');

        // Google checks the signature and expiry; the claims below tie the token to this app.
        try {
            $response = Http::connectTimeout(5)->timeout(10)
                ->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $data['credential']]);
        } catch (ConnectionException) {
            abort(503, 'Could not reach Google. Please try again.');
        }
        $claims = $response->successful() ? $response->json() : [];
        $valid = ($claims['aud'] ?? null) === $clientId
            && in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            && (int) ($claims['exp'] ?? 0) > time()
            && ! empty($claims['sub'])
            && ! empty($claims['email'])
            && in_array($claims['email_verified'] ?? null, [true, 'true'], true);
        abort_unless($valid, 401, 'Google sign-in failed. Please try again.');

        $created = false;
        $user = DB::transaction(function () use ($claims, &$created) {
            $user = User::where('google_id', $claims['sub'])->lockForUpdate()->first();
            if ($user) {
                return $user;
            }

            $hostedEmail = str_ends_with(strtolower($claims['email']), '@gmail.com') || ! empty($claims['hd']);
            abort_unless($hostedEmail, 409, 'Please use email and password to sign in with this address.');
            $user = User::where('email', $claims['email'])->lockForUpdate()->first();
            if ($user) {
                abort_if($user->google_id, 409, 'This email is linked to a different Google account.');
                abort_unless($user->email_verified_at, 409, 'Use Forgot password to verify your email before linking Google.');
                $user->forceFill(['google_id' => $claims['sub']])->save();

                return $user;
            }

            $created = true;

            return User::forceCreate([
                'name' => Str::limit(trim($claims['name'] ?? '') ?: Str::before($claims['email'], '@'), 255, ''),
                'email' => $claims['email'],
                // Unusable until they set one with "Forgot password".
                'password' => Hash::make(Str::random(64)),
                'role' => 'user',
                'google_id' => $claims['sub'],
                'email_verified_at' => now(),
            ]);
        });

        $token = $user->createToken('auth_token')->plainTextToken;
        ActivityLog::record('user_login', "User '{$user->name}' logged in with Google", $user);

        return response()->json([
            'user' => $user->fresh(),
            'token' => $token,
            'token_type' => 'Bearer',
            'created' => $created,
        ]);
    }

    /**
     * Log in
     *
     * Authenticates with email + password and returns an API token.
     *
     * @unauthenticated
     *
     * @bodyParam email string required Example: jane@example.com
     * @bodyParam password string required Example: secret123
     *
     * @response 200 scenario="Success" {"user": {"id": 1, "name": "Jane Doe", "email": "jane@example.com", "role": "user"}, "token": "1|AbCdEf...", "token_type": "Bearer"}
     * @response 401 scenario="Invalid credentials" {"message": "Invalid credentials"}
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (! Auth::attempt($credentials)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], 401);
        }

        $user = User::where('email', $credentials['email'])->first();
        $token = $user->createToken('auth_token')->plainTextToken;

        ActivityLog::record('user_login', "User '{$user->name}' logged in", $user);

        return response()->json([
            'user' => $user,
            'token' => $token,
            'token_type' => 'Bearer',
        ]);
    }

    /**
     * Log out
     *
     * Revokes the API token used for the current request.
     *
     * @authenticated
     *
     * @response 200 {"message": "Successfully logged out"}
     */
    public function logout(Request $request)
    {
        $user = $request->user();
        if ($user) {
            ActivityLog::record('user_logout', "User '{$user->name}' logged out", $user);
            $user->currentAccessToken()->delete();
        }

        return response()->json([
            'message' => 'Successfully logged out',
        ]);
    }

    /**
     * Get the authenticated user
     *
     * @authenticated
     *
     * @response 200 {"id": 1, "name": "Jane Doe", "email": "jane@example.com", "role": "user", "phone": null, "avatar": null}
     */
    public function user(Request $request)
    {
        return response()->json($request->user());
    }

    /**
     * Update profile
     *
     * @authenticated
     *
     * @bodyParam name string The user's full name. Example: Jane D.
     * @bodyParam email string A unique email address. Example: jane@example.com
     * @bodyParam phone string Phone number. Example: +85512345678
     * @bodyParam avatar string Avatar URL. Example: https://example.com/avatar.png
     *
     * @response 200 {"message": "Profile updated successfully", "user": {"id": 1, "name": "Jane D."}}
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:users,email,'.$user->id,
            'phone' => 'nullable|string|max:20',
            'avatar' => 'nullable|string',
        ]);

        if (isset($validated['email']) && $validated['email'] !== $user->email) {
            $request->validate(['current_password' => 'required|string|current_password:sanctum']);
        }

        $user->update($validated);

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => $user,
        ]);
    }

    /**
     * Change password
     *
     * Requires the current password before changing credentials.
     * All other sessions are signed out on success; the session making the
     * request stays active.
     *
     * @authenticated
     *
     * @bodyParam password string required New password, at least 8 characters. Example: newpass123
     * @bodyParam password_confirmation string required Must match password. Example: newpass123
     *
     * @response 200 {"message": "Password changed successfully"}
     */
    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string|current_password:sanctum',
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $validated) {
            $user->update(['password' => Hash::make($validated['password'])]);
            $user->tokens()->whereKeyNot($user->currentAccessToken()->getKey())->delete();
            PasswordBroker::deleteToken($user);
        });

        return response()->json([
            'message' => 'Password changed successfully',
        ]);
    }

    /**
     * Request a password reset token
     *
     * Emails a one-time code to the registered address.
     *
     * @unauthenticated
     *
     * @bodyParam email string required Example: jane@example.com
     *
     * @response 200 {"message": "If an account exists for that email, a reset token has been generated."}
     */
    public function forgotPassword(Request $request)
    {
        $credentials = $request->validate(['email' => 'required|email']);
        $mailer = config('mail.default');
        // A log or failover-to-log transport would persist the plaintext code.
        abort_unless(in_array(config("mail.mailers.$mailer.transport"), [
            'smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun',
        ], true), 503, 'Password reset email is unavailable.');

        PasswordBroker::sendResetLink($credentials, function (User $user, string $token) use ($mailer) {
            Notification::route('mail', $user->email)->notify(new PasswordResetCode($token, $mailer));
        });

        return response()->json(['message' => 'If an account exists, check your email for a reset code.']);
    }

    /**
     * Reset password with a token
     *
     * @unauthenticated
     *
     * @bodyParam email string required Example: jane@example.com
     * @bodyParam token string required The token from the reset request. Example: AbCdEf...
     * @bodyParam password string required New password, at least 8 characters. Example: newpass123
     * @bodyParam password_confirmation string required Must match password. Example: newpass123
     *
     * @response 200 {"message": "Password has been reset successfully. You can now log in."}
     * @response 422 scenario="Invalid/expired token" {"message": "Invalid password reset token."}
     */
    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $result = DB::transaction(function () use ($validated) {
            $user = User::where('email', $validated['email'])->lockForUpdate()->first();
            if (! $user) {
                return PasswordBroker::INVALID_USER;
            }

            return PasswordBroker::reset($validated, function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password), 'email_verified_at' => now()])->save();
                $user->tokens()->delete();
            });
        });

        if ($result !== PasswordBroker::PASSWORD_RESET) {
            return response()->json(['message' => 'Invalid or expired password reset code.'], 422);
        }

        return response()->json([
            'message' => 'Password has been reset successfully. You can now log in.',
        ]);
    }

    /**
     * Upload avatar
     *
     * Uploads/replaces the authenticated user's avatar image.
     *
     * @authenticated
     *
     * @bodyParam avatar file required Image file (jpeg, jpg, png, gif, webp), max 2 MB.
     *
     * @response 200 {"message": "Avatar updated successfully", "avatar": "http://localhost:8000/storage/avatars/abc.png"}
     */
    public function uploadAvatar(Request $request)
    {
        $request->validate([
            'avatar' => 'required|image|mimes:jpeg,jpg,png,gif,webp|max:2048', // 2 MB
        ]);

        $user = $request->user();

        $disk = config('uploads.avatar_disk');
        $oldDisk = $user->avatar_disk;
        $oldPath = $user->avatar_path;
        // Keep pre-Spaces avatars working, including replacement cleanup.
        $localPrefix = rtrim(url(Storage::disk('public')->url('avatars')), '/').'/';
        if (! $oldPath && $user->avatar && str_starts_with($user->avatar, $localPrefix)) {
            $oldDisk = 'public';
            $oldPath = 'avatars/'.substr($user->avatar, strlen($localPrefix));
        }

        $path = $request->file('avatar')->storePublicly('avatars', ['disk' => $disk]);
        if (! $path) {
            return response()->json(['message' => 'Could not save the uploaded image. Please try again.'], 500);
        }
        try {
            $url = url(Storage::disk($disk)->url($path));
            DB::transaction(function () use ($user, $url, $disk, $path, $oldDisk, $oldPath) {
                $user->forceFill(['avatar' => $url, 'avatar_disk' => $disk, 'avatar_path' => $path])->save();
                if ($oldDisk && $oldPath) {
                    FileCleanup::schedule([$oldDisk => [$oldPath]]);
                }
            });
        } catch (\Throwable $error) {
            Storage::disk($disk)->delete($path);
            throw $error;
        }

        return response()->json([
            'message' => 'Avatar updated successfully',
            'user' => $user,
            'avatar' => $url,
        ]);
    }
}
