<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = ['slug', 'name', 'price', 'period', 'color', 'popular', 'features', 'contact_quota', 'message_quota', 'credits', 'interest_express_limit', 'profile_show_limit', 'image_upload_limit', 'is_active'];
    protected function casts(): array { return ['features' => 'array', 'popular' => 'boolean', 'is_active' => 'boolean']; }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    public function computeEndsAt(?\Carbon\Carbon $from = null): ?\Carbon\Carbon
    {
        $start = $from ? $from->copy() : now();
        $period = trim((string) ($this->period ?? ''));
        $lower = strtolower($period);

        if ($period === '' || $period === '-1' || str_contains($lower, 'unlimited') || str_contains($lower, 'until')) {
            return null;
        }

        if (preg_match('/(\d+)\s*day/i', $period, $m)) {
            return $start->addDays(max(1, (int) $m[1]));
        }
        if (preg_match('/(\d+)\s*month/i', $period, $m)) {
            return $start->addMonths(max(1, (int) $m[1]));
        }
        if (preg_match('/(\d+)\s*year/i', $period, $m)) {
            return $start->addYears(max(1, (int) $m[1]));
        }

        return $start->addDays(30);
    }
}
