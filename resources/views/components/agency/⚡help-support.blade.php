<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Mail\Message;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public string $requestType = 'support';
    public string $subject = '';
    public string $priority = 'normal';
    public string $message = '';
    public $screenshot = null;
    public bool $submitted = false;

    private function authorizedUser()
    {
        $user = Auth::user();

        abort_unless(
            $user &&
            $user->isActive() &&
            ($user->isAgencyAdmin() || $user->isAgent()) &&
            $user->agency &&
            $user->agency->status === 'active',
            403
        );

        return $user;
    }

    public function mount(): void
    {
        $this->authorizedUser();
    }

    public function selectType(string $type): void
    {
        $this->authorizedUser();

        abort_unless(
            in_array($type, ['support', 'improvement'], true),
            422
        );

        $this->requestType = $type;
        $this->priority = 'normal';
        $this->submitted = false;
        $this->resetValidation();
    }

    public function removeScreenshot(): void
    {
        $this->authorizedUser();
        $this->reset('screenshot');
        $this->resetValidation('screenshot');
    }

    public function submitRequest(): void
    {
        $user = $this->authorizedUser();

        $this->submitted = false;
        $this->resetValidation();

        $validated = $this->validate([
            'requestType' => 'required|in:support,improvement',
            'subject' => 'required|string|max:150|not_regex:/[\r\n]/',
            'priority' => 'required|in:normal,high,urgent',
            'message' => 'required|string|min:10|max:5000',
            'screenshot' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $key = 'agency-help-support:' . $user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError(
                'submission',
                'Too many requests. Please try again later.'
            );

            return;
        }

        RateLimiter::hit($key, 3600);

        $type = $validated['requestType'] === 'support'
            ? 'Support Request'
            : 'Improvement Suggestion';

        $priority = $validated['requestType'] === 'support'
            ? ucfirst($validated['priority'])
            : 'Not applicable';

        $agency = $user->agency;

        $emailSubject = '[TPX ' . $type . '] '
            . trim($validated['subject']);

        $body = implode("\n", [
            'THAIPROPERTYX - HELP & SUPPORT',
            '',
            'Request Type: ' . $type,
            'Priority: ' . $priority,
            '',
            'Agency: ' . $agency->name,
            'Agency ID: ' . $agency->id,
            'Submitted By: ' . $user->name,
            'Email: ' . $user->email,
            'Role: ' . $user->role,
            'Submitted At: ' . now('Asia/Bangkok')->format('d M Y H:i:s') . ' ICT',
            '',
            'Subject: ' . $validated['subject'],
            '',
            'Message:',
            $validated['message'],
            '',
            'Please reply directly to the registered user.',
        ]);

        try {
            $screenshot = $this->screenshot;

            $sent = Mail::raw(
                $body,
                function (Message $mail) use (
                    $user,
                    $emailSubject,
                    $screenshot
                ) {
                    $mail->to('info@tpxmls.com')
                        ->replyTo($user->email)
                        ->subject($emailSubject);

                    if ($screenshot) {
                        $mail->attachData(
                            $screenshot->get(),
                            'screenshot.' . $screenshot->extension(),
                            [
                                'mime' => $screenshot->getMimeType(),
                            ]
                        );
                    }
                }
            );

            if ($sent === null) {
                throw new \RuntimeException(
                    'Support email was not sent.'
                );
            }

        } catch (\Throwable $exception) {
            report($exception);

            $this->addError(
                'submission',
                'We could not send your request. Please try again later or email info@tpxmls.com directly.'
            );

            return;
        }

        $this->reset([
            'subject',
            'message',
            'priority',
            'screenshot',
        ]);

        $this->submitted = true;
    }
};

?>

<x-agency-ui.layout title="Help & Support">

    <div class="max-w-5xl mx-auto space-y-6">

        {{-- Introduction --}}
        <div>
            <h1 class="text-3xl font-bold text-slate-900">
                How can we help you?
            </h1>

            <p class="mt-2 text-slate-500">
                Contact the ThaiPropertyX team for assistance
                or suggest improvements to the platform.
            </p>
        </div>

        {{-- Request Type Cards --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">

            {{-- Support Request --}}
            <button
                type="button"
                wire:click="selectType('support')"
                class="relative text-left rounded-2xl border-2 p-6 transition
                {{ $requestType === 'support'
                    ? 'border-amber-400 bg-amber-50'
                    : 'border-slate-200 bg-white hover:border-amber-300' }}"
            >
                <div class="w-12 h-12 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center mb-4">

                    <svg class="w-7 h-7" fill="none"
                         stroke="currentColor" stroke-width="1.8"
                         viewBox="0 0 24 24">
                        <path stroke-linecap="round"
                              stroke-linejoin="round"
                              d="M3 14v-3a9 9 0 0 1 18 0v3M3 13h3a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4Zm18 0h-3a2 2 0 0 0-2 2v2a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-4Zm-2 6c0 2-2 3-5 3h-2"/>
                    </svg>

                </div>

                <h2 class="text-lg font-bold text-slate-900">
                    Request Support
                </h2>

                <p class="mt-2 text-sm text-slate-600">
                    Need assistance with your account, property
                    listings, synchronization or technical issues?
                    Our team is here to help.
                </p>

                @if($requestType === 'support')
                    <span class="absolute top-5 right-5 mb-4 w-6 h-6 rounded-full bg-amber-400 text-slate-950 flex items-center justify-center font-bold">
                        ✓
                    </span>
                @endif

            </button>

            {{-- Improvement Suggestion --}}
            <button
                type="button"
                wire:click="selectType('improvement')"
                class="relative text-left rounded-2xl border-2 p-6 transition
                {{ $requestType === 'improvement'
                    ? 'border-amber-400 bg-amber-50'
                    : 'border-slate-200 bg-white hover:border-amber-300' }}"
            >
                <div class="w-12 h-12 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center mb-4">

                    <svg class="w-7 h-7" fill="none"
                         stroke="currentColor" stroke-width="1.8"
                         viewBox="0 0 24 24">
                        <path stroke-linecap="round"
                              stroke-linejoin="round"
                              d="M9 18h6m-5 4h4M8 14a6 6 0 1 1 8 0c-1 1-1 2-1 4H9c0-2 0-3-1-4Z"/>
                    </svg>

                </div>

                <h2 class="text-lg font-bold text-slate-900">
                    Suggest an Improvement
                </h2>

                <p class="mt-2 text-sm text-slate-600">
                    Have an idea for a new feature, future update
                    or a better way to use ThaiPropertyX?
                    We would love to hear from you.
                </p>

                @if($requestType === 'improvement')
                    <span class="absolute top-5 right-5 mb-4 w-6 h-6 rounded-full bg-amber-400 text-slate-950 flex items-center justify-center font-bold">
                        ✓
                    </span>
                @endif

            </button>

        </div>

        {{-- Submission Confirmation --}}
        @if($submitted)

            <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-5">

                <h3 class="font-bold text-emerald-800">
                    Your request has been submitted successfully.
                </h3>

                <p class="mt-1 text-sm text-emerald-700">
                    Thank you for contacting ThaiPropertyX.
                    Our team will review your request and
                    respond to your registered email address.
                </p>

            </div>

        @endif

        {{-- Submission Error --}}
        @error('submission')

            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-700">
                {{ $message }}
            </div>

        @enderror

        {{-- Request Form --}}
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm">

            <div class="px-6 py-5 border-b border-slate-200">

                <h2 class="text-xl font-bold text-slate-900">

                    {{ $requestType === 'support'
                        ? 'Submit a Support Request'
                        : 'Submit an Improvement Suggestion' }}

                </h2>

                <p class="mt-1 text-sm text-slate-500">
                    Please provide as much detail as possible.
                </p>

            </div>

            <form wire:submit="submitRequest"
                  class="p-6 space-y-6">

                <fieldset wire:loading.attr="disabled"
                          wire:target="submitRequest"
                          class="space-y-6">

                    {{-- Subject --}}
                    <div>

                        <label for="support-subject"
                               class="block text-sm font-semibold text-slate-700 mb-2">
                            Subject <span class="text-red-500">*</span>
                        </label>

                        <input
                            id="support-subject"
                            type="text"
                            wire:model="subject"
                            maxlength="150"
                            required
                            placeholder="Briefly describe your request"
                            class="w-full rounded-xl border border-slate-300 px-4 py-3 text-slate-900 focus:border-amber-400 focus:ring-amber-400"
                        >

                        @error('subject')
                            <p class="mt-1 text-sm text-red-600">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>

                    {{-- Priority --}}
                    @if($requestType === 'support')

                        <div>

                            <label for="support-priority"
                                   class="block text-sm font-semibold text-slate-700 mb-2">
                                Priority
                            </label>

                            <select
                                id="support-priority"
                                wire:model="priority"
                                class="w-full rounded-xl border border-slate-300 px-4 py-3 text-slate-900 focus:border-amber-400 focus:ring-amber-400"
                            >
                                <option value="normal">
                                    Normal — General assistance
                                </option>

                                <option value="high">
                                    High — Important issue
                                </option>

                                <option value="urgent">
                                    Urgent — Critical issue
                                </option>

                            </select>

                            @error('priority')
                                <p class="mt-1 text-sm text-red-600">
                                    {{ $message }}
                                </p>
                            @enderror

                        </div>

                    @endif

                    {{-- Message --}}
                    <div>

                        <label for="support-message"
                               class="block text-sm font-semibold text-slate-700 mb-2">
                            Message <span class="text-red-500">*</span>
                        </label>

                        <textarea
                            id="support-message"
                            wire:model="message"
                            rows="7"
                            maxlength="5000"
                            required
                            placeholder="{{ $requestType === 'support'
                                ? 'Please describe the issue you are experiencing...'
                                : 'Please describe your idea and how it would improve the platform...' }}"
                            class="w-full rounded-xl border border-slate-300 px-4 py-3 text-slate-900 focus:border-amber-400 focus:ring-amber-400"
                        ></textarea>

                        @error('message')
                            <p class="mt-1 text-sm text-red-600">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>

                    {{-- Screenshot --}}
                    <div>

                        <label for="support-screenshot"
                               class="block text-sm font-semibold text-slate-700 mb-2">
                            Attach Screenshot
                            <span class="font-normal text-slate-400">
                                (Optional)
                            </span>
                        </label>

                        <div class="rounded-xl border-2 border-dashed border-slate-200 bg-slate-50 p-6">

                            <input
                                id="support-screenshot"
                                type="file"
                                wire:model="screenshot"
                                accept="image/jpeg,image/png,image/webp"
                                class="block w-full text-sm text-slate-500 file:mr-4 file:rounded-lg file:border-0 file:bg-slate-900 file:px-4 file:py-2 file:text-white file:font-semibold hover:file:bg-slate-700"
                            >

                            <p class="mt-3 text-xs text-slate-500">
                                JPG, PNG or WEBP. Maximum file size: 5 MB.
                                Do not include passwords or API credentials.
                            </p>

                            <p wire:loading
                               wire:target="screenshot"
                               class="mt-2 text-sm text-amber-700">
                                Uploading screenshot...
                            </p>

                            @if($screenshot)

                                <div class="mt-4 flex items-center justify-between gap-3">

                                    <span class="text-sm text-slate-600 break-all">
                                        {{ $screenshot->getClientOriginalName() }}
                                    </span>

                                    <button
                                        type="button"
                                        wire:click="removeScreenshot"
                                        class="text-sm font-semibold text-red-600 hover:text-red-800"
                                    >
                                        Remove
                                    </button>

                                </div>

                            @endif

                        </div>

                        @error('screenshot')
                            <p class="mt-1 text-sm text-red-600">
                                {{ $message }}
                            </p>
                        @enderror

                    </div>

                </fieldset>

                {{-- Submit --}}
                <div class="flex flex-wrap items-center justify-between gap-4 pt-5 border-t border-slate-200">

                    <p class="text-xs text-slate-500">
                        Replies will be sent to your registered email address.
                    </p>

                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="submitRequest,screenshot"
                        class="rounded-xl bg-amber-400 px-6 py-3 font-bold text-slate-950 hover:bg-amber-500 transition disabled:opacity-50 disabled:cursor-not-allowed"
                    >

                        <span wire:loading.remove
                              wire:target="submitRequest">
                            Submit Request
                        </span>

                        <span wire:loading
                              wire:target="submitRequest">
                            Sending Request...
                        </span>

                    </button>

                </div>

            </form>

        </div>

        {{-- Direct Contact --}}
        <div class="rounded-xl border border-slate-200 bg-slate-100 p-5">

            <h3 class="font-semibold text-slate-900">
                Prefer to contact us directly?
            </h3>

            <p class="mt-1 text-sm text-slate-600">
                Email our team at
                <a href="mailto:info@tpxmls.com"
                   class="font-semibold text-amber-700 hover:underline">
                    info@tpxmls.com
                </a>
            </p>

        </div>

    </div>

</x-agency-ui.layout>
