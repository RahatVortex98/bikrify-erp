<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class SalaryComponent extends Model
{
    use HasFactory, BelongsToTenant;
    public const EARNING = 'earning';
    public const DEDUCTION = 'deduction';
    public const FIXED = 'fixed';
    public const PERCENT_OF_BASIC = 'percent_of_basic';
    protected $fillable = ['tenant_id', 'salary_structure_id', 'kind', 'name', 'calculation', 'amount', 'sort_order'];
    protected $casts = ['amount' => 'decimal:2'];
    public function structure() { return $this->belongsTo(SalaryStructure::class, 'salary_structure_id'); }
    /** Amount for this component given the basic salary (bcmath-safe 2dp string). */
    public function resolvedAmount(string $basic): string
    {
        if ($this->calculation === self::PERCENT_OF_BASIC) {
            return number_format((float) $basic * (float) $this->amount / 100, 2, '.', '');
        }
        return number_format((float) $this->amount, 2, '.', '');
    }
}
