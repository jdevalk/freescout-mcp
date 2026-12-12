<?php

// Run from the disposable FreeScout installation seeded by smoke.sh.
use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Modules\Mcp\ConversationTools;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$check = function ($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$expectInvalid = function (callable $call) {
    try {
        $call();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Expected a tool error.');
};

$check(config('queue.default') === 'database' && config('mail.driver') === 'log', 'Expected a disposable test instance.');
$user = User::where('email', 'smoke@example.test')->firstOrFail();
$mailbox = Mailbox::where('email', 'ci-mailbox@example.test')->firstOrFail();
$tools = new ConversationTools();
$call = function ($name, $args) use ($tools, $user) {
    return $tools->call($user, $name, (object) $args, true);
};
$list = function ($filters) use ($call, $mailbox) {
    $result = $call('list_conversations', ['mailbox_id' => $mailbox->id] + $filters);
    return array_column($result['conversations'], 'id');
};
$emails = fn() => DB::table('jobs')->where('queue', 'emails')->count();

DB::beginTransaction();
try {
    $customer = ['customer_email' => 'alex@example.test'];
    $new = $customer + ['mailbox_id' => $mailbox->id, 'subject' => 'Invoice 42', 'body' => 'A & B: 50%_!'];
    $record = $call('create_conversation', $new + ['request_id' => 'note']);
    $id = $record['conversation_id'];
    $target = ['conversation_id' => $id];
    $call('add_note', $target + ['body' => 'A & B: 50%_!', 'request_id' => 'second-note']);
    $summary = $call('get_conversation', $target)['conversation'];
    $check($list(['query' => 'A & B']) === [$id], 'Expected one match across multiple notes.');
    $check($list(['query' => 'Invoice']) === [$id], 'Subject search failed.');
    $check($list(['query' => 'alex@']) === [$id], 'Customer search failed.');
    $check($list(['subject' => 'alex@']) === [], 'Subject filter matched another field.');
    $check($list(['query' => '50%_!', 'subject' => 'Invoice', 'status' => 'active',
        'folder' => 'unassigned', 'assignee_id' => 0, 'updated_since' => $summary['updated_at']]) === [$id], 'Combined filters failed.');
    $check($list(['updated_since' => '2099-01-01T00:00:00Z']) === [], 'Time filter failed.');
    $expectInvalid(fn() => $list(['updated_since' => '2026-02-30T12:00:00+01:00']));
    $expectInvalid(fn() => $list(['folder' => 'unknown']));
    $call('assign_conversation', $target + ['user_id' => $user->id, 'request_id' => 'assign']);
    $check($list(['folder' => 'mine', 'assignee_id' => $user->id]) === [$id], 'Mine filter failed.');
    $check($list(['folder' => 'unassigned']) === [], 'Assigned conversation in unassigned.');
    $check($list(['assignee_id' => 0]) === [], 'Assignee filter ignored.');
    $check($list(['query' => 'A & B', 'status' => 'closed']) === [], 'Body search bypassed status filter.');

    $cc = ['cc' => ['copy@example.test', 'other@example.test']];
    $outbound = $cc + ['subject' => 'Outbound', 'body' => 'New email', 'request_id' => 'outbound'] + $new;
    $expectInvalid(fn() => $tools->call($user, 'draft_conversation', (object) $outbound));
    $queued = $emails();
    $draft = $call('draft_conversation', $outbound);
    $check($draft['cc'] === $cc['cc'] && $emails() === $queued, 'Unexpected draft recipients or delivery.');
    $check($list(['query' => 'Outbound']) === [], 'New draft leaked into search.');
    $send = ['conversation_id' => $draft['conversation_id'], 'thread_id' => $draft['thread_id'],
        'recipient' => $draft['recipient'], 'confirm' => true, 'request_id' => 'send-new'];
    $expectInvalid(fn() => $call('send_reply', $send));
    $expectInvalid(fn() => $call('send_reply', $send + ['cc' => ['other@example.test']]));
    $expectInvalid(fn() => $call('send_reply', ['confirm' => false] + $send + $cc));
    $expectInvalid(fn() => $call('send_reply', ['recipient' => 'changed@example.test'] + $send + $cc));
    $draftConversation = Conversation::findOrFail($draft['conversation_id']);
    $draftConversation->subject = 'Edited';
    $draftConversation->save();
    $expectInvalid(fn() => $call('send_reply', $send + $cc));
    $draftConversation->subject = $draft['subject'];
    $draftConversation->save();
    $check($emails() === $queued, 'Unconfirmed recipients queued mail.');
    $sent = $call('send_reply', $send + $cc);
    $check($call('send_reply', $send + $cc) === $sent && $emails() === $queued + 1, 'Expected one queued email after retry.');
    $published = Conversation::findOrFail($draft['conversation_id']);
    $check($published->state == Conversation::STATE_PUBLISHED && $published->threads_count == 1
        && $published->getCcArray() === $cc['cc'], 'Outbound conversation was not published correctly.');
    $check($list(['query' => '%_!']) === [$id], 'Wildcard characters were not literal.');
    $check($list(['query' => 'New email']) === [$published->id], 'Published message search failed.');
    $check($list(['query' => 'alex', 'before_id' => $published->id]) === [$id], 'Cursor was ignored.');
    $lookup = $call('list_customer_conversations', ['customer_email' => 'Alex@example.test']);
    $check(array_column($lookup['conversations'], 'id') === [$published->id, $id], 'Customer lookup failed.');
    $check($call('list_customer_conversations', ['customer_email' => 'lex@example.test'])['conversations'] === [], 'Expected exact email.');
    $restricted = clone $user;
    $restricted->role = User::ROLE_USER;
    $check(!$tools->call($restricted, 'list_customer_conversations', (object) $customer)['conversations'], 'Mailbox access bypassed.');

    $reply = $target + ['body' => 'Unpublished answer', 'request_id' => 'reply'];
    foreach ([['bad'], ['Alex@example.test'], [$mailbox->email], ['a@example.test', 'A@example.test']] as $invalid) {
        $expectInvalid(fn() => $call('draft_reply', $reply + ['cc' => $invalid]));
    }
    $answer = $call('draft_reply', $reply + $cc);
    $check($list(['query' => 'Unpublished answer']) === [], 'Reply draft leaked into search.');
    $confirm = $target + ['thread_id' => $answer['thread_id'], 'recipient' => $answer['recipient'],
        'confirm' => true, 'request_id' => 'send-reply'];
    $expectInvalid(fn() => $call('send_reply', $confirm));
    $thread = Thread::findOrFail($answer['thread_id']);
    $thread->setCc(['changed@example.test']);
    $thread->save();
    $expectInvalid(fn() => $call('send_reply', $confirm + ['cc' => $thread->getCcArray()]));
    $thread->setCc($cc['cc']);
    $thread->setBcc(['hidden@example.test']);
    $thread->save();
    $expectInvalid(fn() => $call('send_reply', $confirm + $cc));
    $thread->setBcc([]);
    $thread->save();
    $call('send_reply', $confirm + $cc);
    $check($thread->fresh()->getCcArray() === $cc['cc'] && $emails() === $queued + 2, 'CC reply failed.');
    $plain = $call('draft_reply', ['request_id' => 'plain'] + $reply);
    $check($plain['cc'] === [], 'Draft inherited CC addresses.');
    // Simulate a reply draft saved before the CC upgrade.
    $legacy = Thread::findOrFail($plain['thread_id']);
    $legacy->setMeta('mcp_reply_draft', hash('sha256', $legacy->body));
    $legacy->save();
    $call('send_reply', ['thread_id' => $plain['thread_id'], 'request_id' => 'send-plain'] + $confirm);
    $check($emails() === $queued + 3, 'Reply without CC failed.');

    for ($i = 0; $i < ConversationTools::PAGE_SIZE - 1; $i++) {
        $published->replicate(['number'])->save();
    }
    $page = $call('list_customer_conversations', $customer);
    $check(count($page['conversations']) === ConversationTools::PAGE_SIZE && $page['next_before_id'] === $published->id, 'Wrong customer cursor.');
    $next = $call('list_customer_conversations', $customer + ['before_id' => $page['next_before_id']]);
    $check(array_column($next['conversations'], 'id') === [$id] && $next['next_before_id'] === null, 'Wrong final customer page.');
} finally {
    DB::rollBack();
}

echo "Conversation tool tests passed.\n";
