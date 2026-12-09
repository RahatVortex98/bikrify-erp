<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class SalaryAdvance extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT = 'draft';
    public const APPROVED = 'approved';
    public const PAID = 'paid';
    public const PARTIALLY_RECOVERED = 'partially_recovered';
    public const RECOVERED = 'recovered';
    public const REJECTED = 'rejected';
    protected $fillable = ['tenant_id', 'employee_id', 'amount', 'advance_date', 'status', 'payment_method', 'cash_bank_account_id', 'recovered_amount', 'notes', 'approved_by', 'paid_at', 'journal_entry_id', 'idempotency_key'];
    protected $casts = ['amount' => 'decimal:2', 'recovered_amount' => 'decimal:2', 'advance_date' => 'date', 'paid_at' => 'datetime'];
    public function employee() { return $this->belongsTo(Employee::class); }
    public function cashBankAccount() { return $this->belongsTo(CashBankAccount::class); }
    public function journalEntry() { return $this->belongsTo(JournalEntry::class); }
    public function outstanding(): string
    {
        return number_format(max(0, (float) $this->amount - (float) $this->recovered_amount), 2, '.', '');
    }
    public function isRecoverable(): bool
    {
        return in_array($this->status, [self::PAID, self::PARTIALLY_RECOVERED], true);
    }
}
