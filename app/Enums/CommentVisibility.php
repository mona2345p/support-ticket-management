<?php

namespace App\Enums;

enum CommentVisibility: string
{
    case CustomerVisible = 'CustomerVisible';
    case InternalNote = 'InternalNote';
}
