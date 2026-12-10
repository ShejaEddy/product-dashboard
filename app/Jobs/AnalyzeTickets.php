<?php

namespace App\Jobs;

use App\Models\AiReview;
use App\Services\AiReviews;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class AnalyzeTickets implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return $this->reviewId;
    }

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $reviewId) {}

    public function handle(AiReviews $reviews): void
    {
        $review = AiReview::findOrFail($this->reviewId);
        app()->setLocale($review->input['locale'] ?? 'en');
        $reviews->analyze($review);
    }

    public function failed(?Throwable $exception): void
    {
        AiReview::whereKey($this->reviewId)->whereIn('state', ['prepared', 'analyzing'])->update(['state' => 'failed', 'error' => 'AI analysis was interrupted. No automatic retry is performed. Check results before starting another paid request.', 'updated_at' => now()]);
        if ($review = AiReview::find($this->reviewId)) {
            app(AiReviews::class)->pauseAutomatic($review);
        }
    }
}
