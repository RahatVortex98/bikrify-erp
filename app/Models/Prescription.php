<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class Prescription extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const VERIFIED = 'verified';
    public const PARTIALLY_DISPENSED = 'partially_dispensed';
    public const FULLY_DISPENSED = 'fully_dispensed';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    public const DISPENSABLE = [self::VERIFIED, self::PARTIALLY_DISPENSED];
    protected $fillable = ['tenant_id', 'branch_id', 'reference', 'patient_name', 'patient_contact', 'prescriber_name', 'prescription_date', 'valid_until', 'status', 'notes', 'attachment_path', 'attachment_name', 'created_by', 'verified_by', 'verified_at', 'rejection_reason', 'cancelled_by', 'cancelled_at'];
    protected $casts = ['prescription_date' => 'date', 'valid_until' => 'date', 'verified_at' => 'datetime', 'cancelled_at' => 'datetime'];
    public function branch() { return $this->belongsTo(Branch::class); }
    public function items() { return $this->hasMany(PrescriptionItem::class); }
    public function dispensings() { return $this->hasMany(PrescriptionDispensing::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function verifier() { return $this->belongsTo(User::class, 'verified_by'); }
    public function isExpiredByDate(): bool
    {
        return $this->valid_until !== null && $this->valid_until->lt(now()->startOfDay());
    }
    /** A prescription whose validity date passed is not dispensable, whatever its stored status. */
    public function canDispense(): bool
    {
        return in_array($this->status, self::DISPENSABLE, true) && ! $this->isExpiredByDate();
    }
    public function remainingQuantity(): float
    {
        return (float) $this->items->sum(fn ($item) => max(0, (float) $item->quantity_prescribed - (float) $item->quantity_dispensed));
    }
}
