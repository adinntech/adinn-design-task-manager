<?php

namespace App\Support\Chat;

use App\Models\DesignTaskComment;

/**
 * Renders a task-chat message with its @mentions highlighted. The text is escaped first; only "@Name" of a person,
 * or "@Group" of a role, the message actually tagged (design_task_comments.recipients) is marked. A message without
 * tags renders exactly as before (escaped text).
 */
class ChatMentions
{
    /**
     * The message's recipients (To:), highlighted above the text: a role group once by its name, each other person
     * by name. Empty for an untagged message.
     */
    public static function to(DesignTaskComment $comment): string
    {
        $chips = [];
        foreach ((array) ($comment->recipients ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $key = ! empty($r['via']) ? 'r:'.$r['via'] : 'u:'.($r['id'] ?? '');
            $label = ! empty($r['via']) ? (string) ($r['via_label'] ?? $r['via']) : (string) ($r['name'] ?? '');
            $role = ! empty($r['via']) ? (string) $r['via'] : (string) ($r['role'] ?? '');
            if ($label !== '' && ! isset($chips[$key])) {
                // A person: their name, with the role they have in the job (an older group tag: the group's name).
                $as = empty($r['via']) && $role !== '' ? '<small>'.e(\App\Services\Operations\JobGroupChatService::roleLabel($role)).'</small>' : '';
                $chips[$key] = '<span class="cb-to-tag role-'.e($role).'" title="'.e(trim($label.' '.strip_tags($as))).'">@'.e($label).$as.'</span>';
            }
        }

        return $chips === [] ? '' : '<div class="cb-msg-to" data-testid="chat-msg-to"><span>Tagged:</span>'.implode('', $chips).'</div>';
    }

    public static function html(DesignTaskComment $comment): string
    {
        $html = e((string) $comment->comment);
        $labels = [];
        foreach ((array) ($comment->recipients ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }
            foreach ([$r['name'] ?? null, $r['via_label'] ?? null] as $label) {
                if (is_string($label) && trim($label) !== '') {
                    $labels[e('@'.trim($label))] = true;
                }
            }
        }
        if ($labels === []) {
            return $html;
        }
        $keys = array_keys($labels);
        usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a)); // "@Operational Team Head" before "@Operational Team"
        $pattern = '/'.implode('|', array_map(fn ($k) => preg_quote($k, '/'), $keys)).'/u';

        return preg_replace($pattern, '<span class="cb-mention">$0</span>', $html) ?? $html;
    }
}
