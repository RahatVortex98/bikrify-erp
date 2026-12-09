<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class PayrollRun extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const PAID = 'paid';
    protected $fillable = ['tenant_id', 'branch_id', 'period_start', 'period_end', 'month', 'status', 'is_supplementary', 'corrects_run_id', 'total_gross', 'total_deductions', 'total_net', 'approved_by', 'approved_at', 'paid_by', 'paid_at', 'payment_method', 'cash_bank_account_id', 'journal_entry_id', 'payment_journal_entry_id', 'idempotency_key'];
    protected $casts = ['period_start' => 'date', 'period_end' => 'date', 'is_supplementary' => 'boolean', 'total_gross' => 'decimal:2', 'total_deductions' => 'decimal:2', 'total_net' => 'decimal:2', 'approved_at' => 'datetime', 'paid_at' => 'datetime'];
    public function branch() { return $this->belongsTo(Branch::class); }
    public function cashBankAccount() { return $this->belongsTo(CashBankAccount::class); }
    public function items() { return $this->hasMany(PayrollItem::class); }
    public function correctsRun() { return $this->belongsTo(self::class, 'corrects_run_id'); }
    public function journalEntry() { return $this->belongsTo(JournalEntry::class); }
    public function paymentJournalEntry() { return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id'); }
    public function isDraft(): bool { return $this->status === self::DRAFT; }
    public function isImmutable(): bool { return in_array($this->status, [self::APPROVED, self::PAID], true); }
}
