<?php

namespace HoomanMirghasemi\Sms\Models;

use Illuminate\Support\Facades\Schema;

use HoomanMirghasemi\Sms\Database\Factories\SmsReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * App\Models\SmsReport.
 *
 * @property int                             $id                   identifier
 * @property string|null                     $mobile               mobile number sms sent to
 * @property string|null                     $message              sms text
 * @property string|null                     $from                 name of sms sender provider
 * @property string|null                     $number               sender number
 * @property string|null                     $web_service_response sms provider webservice response
 * @property string|null                     $provider_message_id  the provider's id of the message (when the driver has one)
 * @property string|null                     $local_id             caller reference sent to the provider
 * @property int|null                        $delivery_status      last delivery status code reported by the provider
 * @property \Illuminate\Support\Carbon|null $delivery_status_at   when delivery_status last changed
 * @property bool                            $success              boolean: successful webservice response or fail
 * @property \Illuminate\Support\Carbon|null $created_at           when this record created
 * @property \Illuminate\Support\Carbon|null $updated_at           the record last updated time
 *
 * @method static \Illuminate\Database\Eloquent\Builder|SmsReport newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|SmsReport newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|SmsReport query()
 *
 * @mixin \Eloquent
 */
class SmsReport extends \Illuminate\Database\Eloquent\Model
{
    use HasFactory;

    public const TABLE = 'sms_reports';

    /**
     * The model table name in database.
     *
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * An array of attribute names that are mass assignable in the database.
     *
     * @var string[]
     */
    protected $fillable = [
        'cell',
        'message',
        'from',
        'number',
        'web_service_response',
        'success',
        'provider_message_id',
        'local_id',
        'delivery_status',
        'delivery_status_at',
    ];

    protected $casts = [
        'success'            => 'boolean',
        'delivery_status'    => 'integer',
        'delivery_status_at' => 'datetime',
    ];

    protected static ?bool $hasDeliveryColumns = null;

    /**
     * Whether the delivery columns exist (they come from a migration that older installs may not
     * have run yet, so nothing in this package may depend on them being there).
     */
    public static function hasDeliveryColumns(): bool
    {
        return static::$hasDeliveryColumns ??= static::probeDeliveryColumns();
    }

    protected static function probeDeliveryColumns(): bool
    {
        try {
            return Schema::hasColumn(self::TABLE, 'provider_message_id');
        } catch (\Throwable $e) {
            // Very old SQLite builds (< 3.26) lack pragma_table_xinfo, which hasColumn() relies on.
            try {
                // Raw on purpose: SQLite reads an unknown double-quoted identifier as a string, not an error.
                static::query()->selectRaw('provider_message_id')->limit(1)->get();

                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }
    }

    /**
     * Attributes for a provider message id, local id and status; empty when the columns are missing.
     */
    public static function deliveryAttributes(?string $providerMessageId, ?string $localId = null, ?int $status = null): array
    {
        if (!static::hasDeliveryColumns()) {
            return [];
        }

        return [
            'provider_message_id' => $providerMessageId,
            'local_id'            => $localId,
            'delivery_status'     => $status,
            'delivery_status_at'  => null === $status ? null : now(),
        ];
    }

    /**
     * Forget the cached column check (for tests that migrate in between).
     */
    public static function flushColumnCache(): void
    {
        static::$hasDeliveryColumns = null;
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */
    protected static function newFactory()
    {
        return new SmsReportFactory();
    }
}
