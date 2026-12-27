<?php

namespace App\Http\Controllers;

use App\Actions\EnquiryAccess;
use App\Models\AssistedDraft;
use App\Models\Enquiry;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JobPhotoController extends Controller
{
    public function __invoke(string $path): StreamedResponse
    {
        if (str_starts_with($path, 'drafts/')) {
            $user = auth()->user();
            abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 404);
            $draft = AssistedDraft::activeFor($user->id)->findOrFail(explode('/', $path)[1]);
            abort_unless(in_array($path, $draft->payload['photos'] ?? [], true), 404);
        }

        if (str_starts_with($path, 'enquiries/')) {
            $enquiry = Enquiry::where('reference', explode('/', $path)[1])->firstOrFail();
            $user = auth()->user();
            $administrator = $user?->hasVerifiedEmail() && $user->can('access administration');
            abort_unless($administrator || EnquiryAccess::allowed($enquiry), 404);
            abort_unless(collect($enquiry->conversation)->pluck('photos')->flatten()->containsStrict($path), 404);
        }

        $disk = Storage::disk();
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, headers: [
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
