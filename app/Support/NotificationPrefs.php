<?php

namespace App\Support;

use App\Models\User;

/**
 * A user's notification choices (GET/PUT auth/notification-preferences). The server honours them when listing:
 * a notification carrying a category the user switched off is not shown to them (and not counted unread).
 * `sound` is a client-side alert and only stored.
 */
class NotificationPrefs
{
    public const DEFAULTS = ['newTasks' => true, 'returns' => true, 'assignments' => true, 'sound' => false];

    /** notification category (notifications.category) → the preference that controls it */
    public const CATEGORIES = ['new_task' => 'newTasks', 'returned' => 'returns', 'assignment' => 'assignments'];

    public static function for(User $user): array
    {
        return array_merge(self::DEFAULTS, array_intersect_key((array) $user->notification_prefs, self::DEFAULTS));
    }

    public static function save(User $user, array $input): array
    {
        $prefs = array_merge(self::for($user), array_map('boolval', array_intersect_key($input, self::DEFAULTS)));
        $user->forceFill(['notification_prefs' => $prefs])->save();

        return $prefs;
    }

    /** @return list<string> notification categories this user switched off */
    public static function disabledCategories(User $user): array
    {
        $prefs = self::for($user);

        return array_keys(array_filter(self::CATEGORIES, fn ($pref) => ! $prefs[$pref]));
    }
}
