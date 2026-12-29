{{-- Job Chat conversation (JobChatController::show): the job's task chat, in the task chat's message markup (partials.task-chat-styles). --}}
@php
    $roleLabel = fn ($role) => \App\Services\Operations\JobGroupChatService::roleLabel($role);
    $lastRead = (int) ($lastRead ?? PHP_INT_MAX);
    $unreadTotal = $messages->filter(fn ($c) => $c->id > $lastRead && (int) $c->user_id !== (int) $me->id)->count();
    $dividerShown = false;
@endphp
@forelse($messages as $comment)
    @php
        $isMe = (int) $comment->user_id === (int) $me->id;
        $chatRole = $comment->user?->role ?? 'default';
        $mentionsMe = collect($comment->recipients ?? [])->contains(fn ($r) => (int) ($r['id'] ?? 0) === (int) $me->id);
    @endphp
    @if(! $dividerShown && $unreadTotal > 0 && ! $isMe && $comment->id > $lastRead)
        @php $dividerShown = true; @endphp
        <div class="cb-unread-divider" data-testid="job-chat-unread-divider"><span>{{ $unreadTotal }} unread {{ \Illuminate\Support\Str::plural('message', $unreadTotal) }}</span></div>
    @endif
    <div class="cb-msg {{ $isMe ? 'is-me' : 'is-them' }} {{ $mentionsMe && ! $isMe ? 'is-mentioned' : '' }}" data-testid="job-chat-message" data-id="{{ $comment->id }}">
        <div class="cb-who">
            <span data-testid="job-chat-sender">{{ $isMe ? 'You' : ($comment->user?->name ?? 'User') }}</span>
            <span class="role-pill role-{{ $chatRole }}">{{ $roleLabel($chatRole) }}</span>
        </div>
        <div class="cb-bubble">{!! \App\Support\Chat\ChatMentions::to($comment) !!}{!! \App\Support\Chat\ChatMentions::html($comment) !!}</div>
        @if($comment->attachments->isNotEmpty())
            <div class="cb-files">
                @foreach($comment->attachments as $attachment)
                    @if(str_contains((string) $attachment->path, '__rework-voice-') || str_starts_with((string) $attachment->mime_type, 'audio/'))
                        <audio class="cb-voice" controls preload="metadata" src="{{ $attachment->url }}"></audio>
                    @elseif(str_starts_with((string) $attachment->mime_type, 'image/'))
                        <a class="cb-img" href="{{ $attachment->url }}" target="_blank" rel="noopener"><img src="{{ $attachment->url }}" alt="{{ $attachment->original_name }}" loading="lazy"></a>
                    @endif
                    <div class="cb-file">
                        <span class="cb-file-name" title="{{ $attachment->original_name }}">{{ $attachment->original_name }}</span>
                        <a target="_blank" rel="noopener" href="{{ $attachment->url }}">Open</a>
                        <a href="{{ $attachment->url }}" download>Download</a>
                    </div>
                @endforeach
            </div>
        @endif
        <div class="cb-time">{{ $comment->created_at?->format('d M · h:i A') }}</div>
    </div>
@empty
    <div class="cb-empty" data-testid="job-chat-empty"><strong>No messages yet</strong>Start the conversation about this job. Type @ to tag someone.</div>
@endforelse
