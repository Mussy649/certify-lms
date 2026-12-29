<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CertificationStatus;
use App\Http\Requests\QaThread\IndexRequest;
use App\Models\QaThread;
use App\UseCases\QaThread\IndexAction;
use App\UseCases\QaThread\ShowAction;
use Illuminate\View\View;

/**
 * 質問掲示板の閲覧 Controller。一般用(受講生 / コーチ)と管理者用のルートで共用する。
 */
class QaThreadController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View
    {
        $filters = $request->filters();

        return view('qa-thread.index', [
            ...$action($request->user(), $filters),
            'filters' => $filters,
            'publishedStatus' => CertificationStatus::Published,
        ]);
    }

    public function show(QaThread $thread, ShowAction $action): View
    {
        $this->authorize('view', $thread);

        return view('qa-thread.show', ['thread' => $action($thread)]);
    }
}
