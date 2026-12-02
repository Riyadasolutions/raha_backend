<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Security policy (single row) + password rules (port of front security_service.ts). */
class SecurityPolicy
{
    private static ?array $cached = null;

    public static function get(): array
    {
        if (self::$cached !== null) {
            return self::$cached;
        }
        $row = DB::table('security_policies')->orderBy('id')->first();
        $stored = $row ? json_decode($row->policy, true) : [];

        return self::$cached = array_merge(raha('rbac.defaultSecurityPolicy', []), $stored ?: []);
    }

    public static function forget(): void
    {
        self::$cached = null;
    }

    /** @return array<int, array{id: string, label: string, ok: bool}> */
    public static function passwordRules(string $password, ?array $policy = null, array $context = []): array
    {
        $p = $policy ?? self::get();
        $rules = [['id' => 'len', 'label' => "{$p['minimumPasswordLength']} أحرف على الأقل", 'ok' => mb_strlen($password) >= $p['minimumPasswordLength']]];
        if ($p['requireUppercase']) {
            $rules[] = ['id' => 'up', 'label' => 'حرف كبير (A-Z)', 'ok' => (bool) preg_match('/[A-Z]/', $password)];
        }
        if ($p['requireLowercase']) {
            $rules[] = ['id' => 'low', 'label' => 'حرف صغير (a-z)', 'ok' => (bool) preg_match('/[a-z]/', $password)];
        }
        if ($p['requireNumber']) {
            $rules[] = ['id' => 'num', 'label' => 'رقم', 'ok' => (bool) preg_match('/\d/', $password)];
        }
        if ($p['requireSpecialCharacter']) {
            $rules[] = ['id' => 'sym', 'label' => 'رمز خاص', 'ok' => (bool) preg_match('/[^A-Za-z0-9]/', $password)];
        }
        if ($p['preventCommonPasswords']) {
            $rules[] = ['id' => 'common', 'label' => 'ليست كلمة مرور شائعة أو سهلة التخمين', 'ok' => ! in_array(mb_strtolower($password), raha('rbac.commonPasswords', []), true) && ! self::guessable($password, $context)];
        }

        return $rules;
    }

    public static function passwordValid(string $password, array $context = []): bool
    {
        return collect(self::passwordRules($password, null, $context))->every(fn ($r) => $r['ok']);
    }

    private const SEQUENCES = ['123456', '234567', '345678', '456789', '567890', '654321', '098765', 'abcdef', 'qwerty', 'asdfgh', 'zxcvbn'];

    private const LEET = ['@' => 'a', '4' => 'a', '0' => 'o', '3' => 'e', '$' => 's', '5' => 's', '7' => 't', '!' => 'i', '8' => 'b'];

    /**
     * Guessable even when it looks complex ("P@ssw0rd1234", "Admin@123456", "Raha@1234567"): after undoing look-alike
     * characters it contains a common word, the system name, or the user's own username / name; or it is a keyboard / number
     * run or one repeated character. Mirrors the front passwordRules (src/services/security_service.ts).
     *
     * @param  list<string>  $context  the account's username, name, email: pieces of 3+ characters are refused
     */
    public static function guessable(string $password, array $context = []): bool
    {
        $raw = mb_strtolower($password);
        $leet = strtr($raw, self::LEET);
        // "1" reads as i or l; check both spellings.
        $forms = array_map(fn ($one) => preg_replace('/[^a-z]/', '', str_replace('1', $one, $leet)), ['i', 'l']);
        foreach (array_merge(raha('rbac.guessableWords', []), self::contextWords($context)) as $w) {
            if ($w === '') {
                continue;
            }
            foreach ($forms as $f) {
                if (str_contains($f, $w)) {
                    return true;
                }
            }
            if (str_contains($raw, $w)) {
                return true;
            }
        }
        foreach (self::SEQUENCES as $seq) {
            if (str_contains($raw, $seq)) {
                return true;
            }
        }

        return (bool) preg_match('/(.)\1{5,}/u', $raw);
    }

    /** @return list<string> lower-case pieces (3+ characters) of the account's username, name and email. */
    private static function contextWords(array $context): array
    {
        $out = [];
        foreach ($context as $v) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $v)) ?: [] as $piece) {
                if (mb_strlen($piece) >= 3) {
                    $out[] = $piece;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** Words about the account that a password must not contain. */
    public static function contextOf(User $user): array
    {
        return array_values(array_filter([$user->username, $user->name, strstr((string) $user->email, '@', true) ?: null]));
    }

    /** @return array{expired: bool, daysLeft: ?int, expiresAt: ?string} */
    public static function passwordStatus(User $user): array
    {
        $p = self::get();
        if (! $p['passwordExpirationEnabled'] || ! $user->password_changed_at) {
            return ['expired' => false, 'daysLeft' => null, 'expiresAt' => null];
        }
        $expires = $user->password_changed_at->copy()->addDays($p['passwordExpirationDays']);
        $daysLeft = (int) ceil(now()->diffInSeconds($expires, false) / 86400);

        return ['expired' => $expires->isPast(), 'daysLeft' => $daysLeft, 'expiresAt' => iso($expires)];
    }

    /** suspended > locked > expired > mustChange > active */
    public static function accountState(User $user): string
    {
        if ($user->suspended || ! $user->active) {
            return 'suspended';
        }
        if ($user->isLocked()) {
            return 'locked';
        }
        if (self::passwordStatus($user)['expired']) {
            return 'expired';
        }

        return $user->must_change_password ? 'mustChange' : 'active';
    }

    public static function mfaRequired(User $user): bool
    {
        $p = self::get();

        return match ($p['mfaPolicy']) {
            'all' => true,
            'roles' => count(array_intersect($user->roleIds(), $p['mfaRequiredRoles'] ?? [])) > 0,
            default => false,
        };
    }

    /** Validation of an edited policy; returns the first Arabic error or null. */
    public static function validate(array $p): ?string
    {
        if ($p['passwordExpirationDays'] < 1 || $p['passwordExpirationDays'] > 730) {
            return 'مدة صلاحية كلمة المرور يجب أن تكون بين 1 و730 يومًا.';
        }
        if ($p['passwordExpirationWarningDays'] >= $p['passwordExpirationDays']) {
            return 'مدة التنبيه يجب أن تكون أقل من مدة الصلاحية.';
        }
        if ($p['minimumPasswordLength'] < 8 || $p['minimumPasswordLength'] > 64) {
            return 'الحد الأدنى لطول كلمة المرور بين 8 و64.';
        }
        if ($p['maxFailedLoginAttempts'] < 1) {
            return 'عدد المحاولات الفاشلة يجب أن يكون 1 على الأقل.';
        }
        if ($p['idleWarningMinutes'] >= $p['idleTimeoutMinutes']) {
            return 'وقت التحذير يجب أن يكون أقل من مهلة الخمول.';
        }
        if ($p['mfaPolicy'] === 'roles' && empty($p['mfaRequiredRoles'])) {
            return 'اختر دورًا واحدًا على الأقل يتطلب المصادقة متعددة العوامل.';
        }

        return null;
    }
}
