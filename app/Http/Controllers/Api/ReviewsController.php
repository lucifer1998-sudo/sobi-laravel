<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyReview;
use App\Services\Reviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Staff side of a listing's reviews (the listing editor's Testimonials).
 * Reviews left on Sobi can be edited, replied to and deleted. Reviews synced
 * from Hospitable (Airbnb, Vrbo and so on) can only be deleted, which hides
 * them from the listing.
 */
class ReviewsController extends Controller
{
    public const PER_PAGE = 10;

    public function index(string $propertyId): JsonResponse
    {
        $property = Property::findOrFail($propertyId);

        $reviews = PropertyReview::with('booking:id,reference,check_in,check_out')
            ->where('property_id', $property->id)
            ->latest('reviewed_at')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->through(fn (PropertyReview $review) => self::format($review));

        return response()->json($reviews);
    }

    /**
     * Fetches this listing's reviews from Hospitable. Only reads from
     * Hospitable; reviews staff deleted stay deleted.
     */
    public function sync(string $propertyId): JsonResponse
    {
        $property = Property::findOrFail($propertyId);

        $exitCode = Artisan::call('hospitable:sync-reviews', ['--property' => $property->id]);
        if ($exitCode !== 0) {
            return response()->json(['message' => 'Hospitable did not answer. Try again in a minute.'], 502);
        }

        return $this->index($property->id);
    }

    public function update(Request $request, string $id, Reviews $reviews): JsonResponse
    {
        $validated = $request->validate(Reviews::rules());

        return response()->json(self::format($reviews->update(PropertyReview::findOrFail($id), $validated)));
    }

    public function reply(Request $request, string $id, Reviews $reviews): JsonResponse
    {
        $validated = $request->validate(['text' => 'nullable|string|max:2000']);

        return response()->json(self::format($reviews->reply(PropertyReview::findOrFail($id), $validated['text'] ?? null)));
    }

    public function destroy(string $id, Reviews $reviews): JsonResponse
    {
        $reviews->delete(PropertyReview::findOrFail($id));

        return response()->json(['deleted' => true]);
    }

    /**
     * A review in the form's shape: categories keyed by name.
     */
    public static function format(PropertyReview $review): array
    {
        $categories = [];
        foreach ($review->detailed_ratings ?? [] as $rating) {
            $categories[$rating['type']] = $rating['rating'];
        }

        return [
            'id' => $review->id,
            'platform' => $review->platform,
            'reviewer_name' => $review->reviewer_name,
            'rating' => $review->rating,
            'categories' => $categories,
            'comment' => $review->comment,
            'private_feedback' => $review->private_feedback,
            'reply' => $review->responses[0]['text'] ?? null,
            'reviewed_at' => $review->reviewed_at,
            'booking' => $review->booking ? [
                'id' => $review->booking->id,
                'reference' => $review->booking->reference,
                'check_in' => $review->booking->check_in->toDateString(),
                'check_out' => $review->booking->check_out->toDateString(),
            ] : null,
        ];
    }
}
