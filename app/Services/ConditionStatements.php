<?php

namespace App\Services;

use App\Mail\Bookings\ConditionStatementRequest;
use App\Mail\Bookings\ConditionStatementSigned;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\ConditionStatement;
use App\Models\ConditionStatementTemplate;
use App\Models\User;
use App\Support\StaffEmails;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The apartment condition statement for long stays:
 *
 *  1. sendDue(): the day before check-in, each booked long stay gets a
 *     statement (a copy of the listing's checklist) and an email with the
 *     link. It is in My Bookings too.
 *  2. The guest goes room by room, marking each item good or not (with a
 *     note and photos when not), saving as they go, then signs (submit()).
 *  3. Staff countersign (countersign()): the signed PDF goes to the guest and
 *     to staff.
 *
 * Photos and signatures are the guest's, so they live on the private disk.
 */
class ConditionStatements
{
    public const DISK = 'local';

    /**
     * Booked Sobi and manual stays checking in tomorrow (or today, if booked
     * late) that don't have a statement yet, whatever their length. Hospitable
     * bookings are left to staff, who send them from the booking page. Runs
     * daily from the scheduler.
     */
    public function sendDue(): int
    {
        $bookings = Booking::with('property')
            ->where('source', '!=', Booking::SOURCE_HOSPITABLE)
            ->where('status', Booking::STATUS_BOOKED)
            ->whereBetween('check_in', [today()->toDateString(), today()->addDay()->toDateString()])
            ->whereDoesntHave('conditionStatement')
            ->get();

        foreach ($bookings as $booking) {
            $this->send($booking);
        }

        return $bookings->count();
    }

    /**
     * Creates the statement (if there isn't one) and emails it when we have
     * the guest's email. Airbnb doesn't share them, so for those staff copy
     * the link from the booking page instead.
     */
    public function send(Booking $booking): ConditionStatement
    {
        $statement = $booking->conditionStatement ?? $this->createFor($booking);
        $this->email($statement->fresh('booking.property'));

        return $statement;
    }

    /**
     * A copy of the listing's checklist as it is now, with only the rooms and
     * items switched on, so later changes don't alter this booking's.
     */
    public function createFor(Booking $booking): ConditionStatement
    {
        $template = ConditionStatementTemplate::for($booking->property);

        $rooms = [];
        foreach ($template->rooms as $room) {
            if (! $room['enabled']) {
                continue;
            }
            $room['items'] = array_values(array_filter($room['items'], fn (array $item) => $item['enabled']));
            if ($room['items']) {
                $rooms[] = $room;
            }
        }

        return $booking->conditionStatement()->create([
            'token' => Str::random(48),
            'rooms' => $rooms,
            'instructions' => $template->instructions,
            'acknowledgment' => $template->acknowledgment,
            'answers' => [],
        ]);
    }

    public function email(ConditionStatement $statement): void
    {
        $booking = $statement->booking;
        if (! $booking->guest_email) {
            return;
        }

        try {
            Mail::to($booking->guest_email)
                ->locale($booking->guest_locale ?: 'en')
                ->queue(new ConditionStatementRequest($booking->loadMissing('property'), $this->formUrl($statement)));
            $statement->update(['emailed_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('Could not send the condition statement', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }

    public function formUrl(ConditionStatement $statement): string
    {
        $locale = $statement->booking->guest_locale ?: 'en';
        $prefix = $locale === config('app.fallback_locale') ? '' : "/{$locale}";

        return rtrim((string) config('services.frontend.url'), '/').$prefix."/condition-statement/{$statement->token}";
    }

    /**
     * The guest's answers so far. Saved as they go; nothing is checked until
     * they submit.
     */
    public function saveDraft(ConditionStatement $statement, array $answers, ?string $comments, ?string $inspectionDate): void
    {
        $this->ensureOpen($statement);

        $statement->update([
            'answers' => $this->cleanAnswers($statement, $answers),
            'comments' => $comments,
            'inspection_date' => $inspectionDate,
        ]);
    }

    /**
     * A photo of one item. Returns its path, which the guest's answer for the
     * item then lists.
     */
    public function storePhoto(ConditionStatement $statement, string $roomId, string $itemId, UploadedFile $photo): string
    {
        $this->ensureOpen($statement);
        $this->findItem($statement, $roomId, $itemId);

        $existing = $statement->answers[$roomId][$itemId]['photos'] ?? [];
        if (count($existing) >= config('condition_statement.max_photos_per_item')) {
            throw ValidationException::withMessages(['photo' => [__('messages.condition.too_many_photos')]]);
        }

        $path = $photo->store("bookings/{$statement->booking->reference}/condition", self::DISK);

        $answers = $statement->answers ?? [];
        $answers[$roomId][$itemId]['photos'] = [...$existing, $path];
        $answers[$roomId][$itemId]['status'] ??= 'needs_attention';
        $statement->update(['answers' => $answers]);

        return $path;
    }

    public function submit(ConditionStatement $statement, array $answers, ?string $comments, string $inspectionDate, string $signature): void
    {
        $this->ensureOpen($statement);
        $answers = $this->cleanAnswers($statement, $answers);

        $missing = [];
        foreach ($statement->rooms as $room) {
            foreach ($room['items'] as $item) {
                $answer = $answers[$room['id']][$item['id']] ?? null;
                if (! $answer || empty($answer['status'])) {
                    $missing[] = "{$room['id']}.{$item['id']}";
                } elseif ($answer['status'] !== 'good' && trim((string) ($answer['note'] ?? '')) === '') {
                    $missing[] = "{$room['id']}.{$item['id']}.note";
                }
            }
        }
        if ($missing) {
            throw ValidationException::withMessages(['answers' => [__('messages.condition.incomplete')], 'missing' => $missing]);
        }

        $statement->update([
            'answers' => $answers,
            'comments' => $comments,
            'inspection_date' => $inspectionDate,
            'guest_signature_path' => $this->storeSignature($signature, "bookings/{$statement->booking->reference}/condition/guest-signature.png"),
            'submitted_at' => now(),
        ]);

        $this->tellStaff($statement->booking, StaffBookingAlert::STATEMENT_SUBMITTED);
    }

    /**
     * Staff countersign a submitted statement. The signed PDF is stored and
     * emailed to the guest, and to staff.
     */
    public function countersign(ConditionStatement $statement, User $staff, string $signature): void
    {
        if (! $statement->submitted_at) {
            abort(422, 'The guest has not submitted this statement yet.');
        }
        if ($statement->signed_at) {
            abort(422, 'This statement is already signed.');
        }

        $folder = "bookings/{$statement->booking->reference}/condition";
        $statement->update([
            'staff_signature_path' => $this->storeSignature($signature, "{$folder}/staff-signature.png"),
            'signed_by' => $staff->id,
            'signed_at' => now(),
        ]);

        $pdfPath = "{$folder}/condition-statement.pdf";
        Storage::disk(self::DISK)->put($pdfPath, $this->pdf($statement->fresh(['booking.property', 'signer'])));
        $statement->update(['pdf_path' => $pdfPath]);

        $booking = $statement->booking;
        if ($booking->guest_email) {
            Mail::to($booking->guest_email)
                ->locale($booking->guest_locale ?: 'en')
                ->queue(new ConditionStatementSigned($booking->loadMissing('property'), $pdfPath));
        }
        if ($staffEmails = StaffEmails::all()) {
            Mail::to($staffEmails)->queue(new ConditionStatementSigned($booking, $pdfPath, forStaff: true));
        }
    }

    /**
     * The signed statement as a PDF, in English: rooms, each item's state,
     * notes, the guest's photos, comments, and both signatures.
     */
    public function pdf(ConditionStatement $statement): string
    {
        $image = fn (?string $path) => $path && Storage::disk(self::DISK)->exists($path)
            ? 'data:'.(Storage::disk(self::DISK)->mimeType($path) ?: 'image/png').';base64,'.base64_encode(Storage::disk(self::DISK)->get($path))
            : null;

        return Pdf::loadView('pdf.condition-statement', [
            'statement' => $statement,
            'booking' => $statement->booking,
            'image' => $image,
            // Embedded rather than linked, so dompdf never has to fetch it.
            'logo' => 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('assets/images/logo/sobi_logo.png'))),
        ])->output();
    }

    public function delete(ConditionStatement $statement): void
    {
        Storage::disk(self::DISK)->deleteDirectory("bookings/{$statement->booking->reference}/condition");
        $statement->delete();
    }

    /**
     * Keeps only answers for the statement's own items, in the expected shape.
     */
    private function cleanAnswers(ConditionStatement $statement, array $answers): array
    {
        $statuses = config('condition_statement.statuses');
        $clean = [];

        foreach ($statement->rooms as $room) {
            foreach ($room['items'] as $item) {
                $given = $answers[$room['id']][$item['id']] ?? null;
                if (! is_array($given)) {
                    continue;
                }
                $stored = $statement->answers[$room['id']][$item['id']] ?? [];
                $clean[$room['id']][$item['id']] = [
                    'status' => in_array($given['status'] ?? null, $statuses, true) ? $given['status'] : null,
                    'note' => Str::limit(trim((string) ($given['note'] ?? '')), 1000, ''),
                    // Photos only come from uploads, never from what the browser sends.
                    'photos' => array_values(array_intersect($given['photos'] ?? [], $stored['photos'] ?? [])),
                ];
            }
        }

        return $clean;
    }

    private function findItem(ConditionStatement $statement, string $roomId, string $itemId): void
    {
        foreach ($statement->rooms as $room) {
            if ($room['id'] === $roomId && collect($room['items'])->contains('id', $itemId)) {
                return;
            }
        }

        abort(404);
    }

    private function ensureOpen(ConditionStatement $statement): void
    {
        if ($statement->submitted_at) {
            abort(422, __('messages.condition.already_submitted'));
        }
    }

    private function storeSignature(string $signature, string $path): string
    {
        $encoded = str_starts_with($signature, 'data:') ? explode(',', $signature, 2)[1] : $signature;
        $binary = base64_decode($encoded, true);

        if ($binary === false || $binary === '') {
            throw ValidationException::withMessages(['signature' => [__('messages.signature_unreadable')]]);
        }

        Storage::disk(self::DISK)->put($path, $binary);

        return $path;
    }

    private function tellStaff(Booking $booking, string $kind): void
    {
        $staffEmails = StaffEmails::all();
        if ($staffEmails === []) {
            return;
        }

        try {
            Mail::to($staffEmails)->queue(new StaffBookingAlert($booking->loadMissing('property'), $kind));
        } catch (\Throwable $e) {
            Log::error('Could not email staff about a booking', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }
}
