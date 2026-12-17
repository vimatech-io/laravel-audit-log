<?php

declare(strict_types=1);

namespace Vimatech\AuditLog\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Vimatech\AuditLog\Concerns\Auditable;

final class VisibleLease extends Model
{
    use Auditable;

    protected $table = 'leases';

    protected $guarded = [];

    protected $visible = ['id', 'rent_minor', 'tenant_name', 'tenant_phone'];

    protected $hidden = ['tenant_phone'];
}
