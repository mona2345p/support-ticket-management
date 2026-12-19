<?php

namespace App\Scopes;

use App\Support\Access\AccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class VisibleTicketCommentScope implements Scope
{
    public function __construct(private readonly ?AccessContext $context = null) {}

    public function apply(Builder $builder, Model $model): void
    {
        ($this->context ?? AccessContext::current())->visibility()->constrainTicketComments($builder);
    }
}
