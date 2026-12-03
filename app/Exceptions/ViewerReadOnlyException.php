<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** 👁️ 뷰어(읽기 전용) 계정이 무언가를 바꾸려 했다 — `App\Support\ViewerGuard` 가 던진다. 403. */
class ViewerReadOnlyException extends HttpException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(403, $message ?? __('common.viewer_read_only'));
    }
}
