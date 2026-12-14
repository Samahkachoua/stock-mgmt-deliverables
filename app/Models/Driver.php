<?php

namespace App\Models;

use App\Models\Concerns\HasNumericKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A driver (Settings › Drivers), shared by all warehouses. Not linked to
 * delivery notes: a trip (App\Models\Trip) carries the driver.
 *
 * @property string $id
 * @property string $name
 * @property string $licence_no
 * @property string $national_id
 * @property string $phone
 * @property string $truck_no
 */
class Driver extends Model
{
    use HasNumericKey;

    protected $table = 'driver';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'licence_no',
        'national_id',
        'phone',
        'truck_no',
    ];

    /** Trips this driver is on (a driver on a trip can't be deleted). */
    public function tripsCount(): int
    {
        return DB::table('trip')->where('driver_id', $this->id)->count();
    }

    /** "Karim Haddad · TR-77". */
    public function label(): string
    {
        return $this->name.' · '.$this->truck_no;
    }
}
