<?php

namespace App\Livewire;

use App\Models\Announcement;
use App\Models\User;
use App\Support\Ids;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * The announcements banner at the top of every page (Settings › Announcements).
 * Closing one hides it for this session only: the closed ids are kept in the
 * session, which a sign-out throws away and a new sign-in clears
 * (forgetDismissed(), on the Login event), so it shows again next time.
 */
class AnnouncementBanner extends Component
{
    /** Session key of the closed announcement ids. */
    public const SESSION = 'announcements.dismissed';

    /** Shown at once; the rest open with "Show :count more". */
    public const VISIBLE = 3;

    public function dismiss(string $id): void
    {
        if (! Ids::valid($id)) {
            return;
        }

        $dismissed = self::dismissed();

        if (! in_array($id, $dismissed, true)) {
            session()->put(self::SESSION, [...$dismissed, $id]);
        }
    }

    public static function forgetDismissed(): void
    {
        session()->forget(self::SESSION);
    }

    /**
     * @return list<string>
     */
    public static function dismissed(): array
    {
        return array_values(array_map('strval', (array) session(self::SESSION, [])));
    }

    /**
     * What this user should see now: newest start first, without the closed ones.
     *
     * @return Collection<int, Announcement>
     */
    public static function forUser(User $user): Collection
    {
        return Announcement::query()
            ->activeFor($user)
            ->whereNotIn('id', self::dismissed())
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get();
    }

    public function render(): View
    {
        $user = Auth::user();

        return view('livewire.announcement-banner', [
            'announcements' => $user instanceof User ? self::forUser($user) : collect(),
        ]);
    }
}
