<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Comparison of one artwork of the printing files with the Progress Update pictures of its task. */
class PrintPreviewCheck extends Model
{
    public const MATCHED = 'matched';

    public const MISMATCH = 'mismatch';

    public const MISSING = 'missing';

    public const REVIEW = 'review';

    /** The Designer looked at both pictures: it is the same artwork. */
    public const CONFIRMED = 'confirmed';

    /** The Designer goes on without a matching preview, with a reason. */
    public const ACKNOWLEDGED = 'acknowledged';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
