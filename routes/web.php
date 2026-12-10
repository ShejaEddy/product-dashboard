<?php

use App\Http\Controllers\EmailAttachmentController;
use App\Http\Controllers\GmailConnectionController;
use App\Http\Controllers\LocalAgentController;
use App\Http\Middleware\AuthenticateLocalAgent;
use App\Livewire\Desk;
use App\Models\AiReview;
use App\Models\QaReport;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AiReviews;
use App\Services\YouTrack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(User::exists() ? 'dashboard' : 'setup'))->name('home');
Route::get('/setup', function () {
    if (User::exists()) {
        return redirect()->route('login');
    }

    return view('setup');
})->name('setup');
Route::prefix('local-agent')->middleware(AuthenticateLocalAgent::class)->group(function () {
    Route::post('heartbeat', [LocalAgentController::class, 'heartbeat']);
    Route::post('next', [LocalAgentController::class, 'next']);
    Route::post('runs/{run}/event', [LocalAgentController::class, 'event']);
    Route::post('runs/{run}/control', [LocalAgentController::class, 'control']);
    Route::post('runs/{run}/acknowledge', [LocalAgentController::class, 'acknowledge']);
    Route::post('investigations', [LocalAgentController::class, 'registerInvestigation']);
    Route::get('investigations/{investigation}/context', fn (QaReport $investigation) => response()->json(['id' => $investigation->id, 'ticket' => Ticket::whereKey($investigation->ticket_id)->value('identifier'), 'verdict' => $investigation->verdict, 'report' => $investigation->report]));
    Route::post('investigations/{investigation}/findings', [LocalAgentController::class, 'findings']);
    Route::post('reviews/{review}/result', [LocalAgentController::class, 'reviewResult']);
    Route::get('reviews/{review}/source', fn (AiReview $review) => app(AiReviews::class)->intakeSource($review));
    Route::get('reviews/{review}/source/attachments/{attachment}', fn (AiReview $review, int $attachment) => app(AiReviews::class)->intakeSource($review, $attachment))->whereNumber('attachment');
});

Route::middleware('auth')->group(function () {
    Route::get('/integrations/gmail/connect', [GmailConnectionController::class, 'connect'])->name('gmail.connect');
    Route::get('/integrations/gmail/callback', [GmailConnectionController::class, 'callback'])->name('gmail.callback');
    Route::get('/intake/{source}/original', function (string $source) {
        $record = DB::table('intake_sources')->where('id', $source)->first(['raw_email']);
        abort_unless($record && $record->raw_email, 404);

        return response($record->raw_email)->header('Content-Type', 'message/rfc822')->header('Content-Disposition', 'attachment; filename=original.eml')->header('X-Content-Type-Options', 'nosniff');
    })->whereUuid('source')->name('intake.original');
    Route::get('/intake/{source}/attachments/{attachment}', [EmailAttachmentController::class, 'intake'])->whereUuid('source')->whereNumber('attachment')->name('intake.attachment');
    Route::get('/media/{image}', function (string $image) {
        $file = DB::table('draft_images')->where('id', $image)->first();
        abort_unless($file, 404);

        return response($file->content)->header('Content-Type', $file->mime)->header('Content-Disposition', 'inline')->header('X-Content-Type-Options', 'nosniff')->header('Cache-Control', 'private, max-age=300');
    })->whereUuid('image')->name('media.image');
    Route::get('/tickets/{ticket}/attachments/{attachment}', function (Ticket $ticket, string $attachment, YouTrack $youtrack) {
        return $youtrack->download($ticket, $attachment);
    })->name('ticket.attachment');
    Route::livewire('/tickets/{reference}/reminder', Desk::class)->defaults('workspace', 'new-reminder')->name('workspace.ticket-reminder');
    Route::livewire('/tickets/{reference}/{tab?}', Desk::class)->where('tab', 'overview|conversation|qa|reminders|manage')->defaults('workspace', 'ticket')->name('workspace.ticket');
    Route::livewire('/investigations/{reference}', Desk::class)->defaults('workspace', 'investigation')->name('workspace.investigation');
    Route::livewire('/reminders/{reference}', Desk::class)->defaults('workspace', 'reminder')->name('workspace.reminder');
    Route::livewire('/follow-ups/{reference}', Desk::class)->where('reference', 'new|[0-9]+')->defaults('workspace', 'personal')->name('workspace.personal');
    Route::livewire('/drafts/{reference}', Desk::class)->defaults('workspace', 'proposal')->name('workspace.proposal');
    Route::livewire('/requests/{reference}', Desk::class)->defaults('workspace', 'request')->name('workspace.request');
    Route::livewire('/assistance/{reference}', Desk::class)->defaults('workspace', 'assistance')->name('workspace.assistance');
    Route::livewire('/dashboard', Desk::class)->name('dashboard');
    Route::livewire('/desk/{section}', Desk::class)->whereIn('section', ['tickets', 'email', 'reviews', 'reminders', 'qa', 'activity', 'settings', 'reports', 'actions'])->name('desk');
    Route::get('/email/attachments/{message}/{attachment}', EmailAttachmentController::class)->name('email.attachment');
});
