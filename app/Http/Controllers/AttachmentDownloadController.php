<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AttachmentDownloadController extends Controller
{
    public function __invoke(Request $request, string $attachment): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! ctype_digit($attachment)) {
            abort(response('', 404));
        }

        $context = new AccessContext($user);

        $record = Attachment::query()
            ->tap(fn ($query) => $context->visibility()->constrainAttachments($query))
            ->whereKey((int) $attachment)
            ->first();

        if (! $record instanceof Attachment) {
            abort(response('', 404));
        }

        $disk = Storage::disk('private');

        if (! $disk->exists($record->storage_key)) {
            abort(response('', 404));
        }

        return $disk->download($record->storage_key, $record->original_name, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
