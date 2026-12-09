<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountMapping extends Model
{
    use HasFactory, BelongsToTenant;

    public const CASH = 'cash';
    public const BANK = 'bank';
    public const ACCOUNTS_RECEIVABLE = 'accounts_receivable';
    public const INVENTORY = 'inventory';
    public const ACCOUNTS_PAYABLE = 'accounts_payable';
    public const CUSTOMER_ADVANCES = 'customer_advances';
    public const SUPPLIER_ADVANCES = 'supplier_advances';
    public const VAT_PAYABLE = 'vat_payable';
    public const RETAINED_EARNINGS = 'retained_earnings';
    public const SALES_REVENUE = 'sales_revenue';
    public const SALES_RETURN = 'sales_return';
    public const OTHER_INCOME = 'other_income';
    public const COGS = 'cogs';
    public const CASH_SHORTAGE_EXPENSE = 'cash_shortage_expense';
    public const CASH_OVERAGE_INCOME = 'cash_overage_income';
    public const OPENING_BALANCE_EQUITY = 'opening_balance_equity';
    public const SALARY_EXPENSE = 'salary_expense';
    public const SALARY_PAYABLE = 'salary_payable';
    public const EMPLOYEE_ADVANCES = 'employee_advances';
    public const WORK_IN_PROGRESS = 'work_in_progress';
    public const FINISHED_GOODS = 'finished_goods';
    public const SCRAP_LOSS = 'scrap_loss';

    public const KEYS = [
        self::CASH, self::BANK, self::ACCOUNTS_RECEIVABLE, self::INVENTORY,
        self::ACCOUNTS_PAYABLE, self::CUSTOMER_ADVANCES, self::SUPPLIER_ADVANCES,
        self::VAT_PAYABLE, self::RETAINED_EARNINGS, self::SALES_REVENUE,
        self::SALES_RETURN, self::OTHER_INCOME, self::COGS,
        self::CASH_SHORTAGE_EXPENSE, self::CASH_OVERAGE_INCOME, self::OPENING_BALANCE_EQUITY,
        self::SALARY_EXPENSE, self::SALARY_PAYABLE, self::EMPLOYEE_ADVANCES,
        self::WORK_IN_PROGRESS, self::FINISHED_GOODS, self::SCRAP_LOSS,
    ];

    protected $fillable = ['tenant_id', 'key', 'account_id', 'branch_id'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
