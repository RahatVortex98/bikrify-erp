<?php
namespace App\Models;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
class BatchRecall extends Model
{
    use HasFactory, BelongsToTenant;
    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';
    public const ACTIVE = 'active';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';
    protected $fillable = ['tenant_id', 'reference', 'manufacturer', 'product_id', 'batch_number', 'batch_id', 'reason', 'severity', 'recall_date', 'source', 'document_path', 'document_name', 'initiated_by', 'approved_by', 'approved_at', 'status', 'completed_at', 'affected_stock_snapshot'];
    protected $casts = ['recall_date' => 'date', 'approved_at' => 'datetime', 'completed_at' => 'datetime', 'affected_stock_snapshot' => 'array'];
    public function product() { return $this->belongsTo(Product::class); }
    public function batch() { return $this->belongsTo(Batch::class); }
    public function initiator() { return $this->belongsTo(User::class, 'initiated_by'); }
    public function approver() { return $this->belongsTo(User::class, 'approved_by'); }
}
