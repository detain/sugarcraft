<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\ToolCall;

/**
 * The one decision that answers a protect-files policy question from the
 * session's {@see PolicyPathGrants} — shared by every surface that consumes
 * such a question (the engine pump, the served pump, the modal), so the same
 * question cannot be answered one way in the TUI and another way over the
 * wire.
 *
 * A policy question is TWO questions asked at once: the protect-files hook
 * asks because the call names a policy path, and the permission gate may
 * ALSO have asked because the tool itself needs approval. Answering the
 * policy half ("always this file") answers the gate half only where the
 * owner ruled the two are the same subject — a PATH tool (Edit/Write/Read
 * name the very file the grant covers). A Bash question keeps its gate half:
 * the command may do more than touch that file, so the ordinary session grant
 * flow must answer it in its own words.
 *
 * Mirrors no upstream — this is the original session-grant shape.
 */
final class PolicyGrantDecision
{
    /**
     * Does $policy answer the live hook result $ask, given the ordinary
     * session grants $gateGrants the same surface already consults?
     *
     * @param array<int, array<string, mixed>> $gateGrants The saved/native
     *        grant list, exactly as {@see PermissionPrompt::grantCovers()}
     *        receives it.
     */
    public static function covers(PolicyPathGrants $policy, array $gateGrants, ToolCall $toolCall, HookResult $ask, ?string $projectRoot): bool
    {
        if (!$ask->isPolicyRememberable() || $ask->policyScope === null) {
            return false;
        }

        if (!$ask->policyScope->coveredBy($policy)) {
            return false;
        }

        return self::gateHalfAnswered($ask->askedBy, $gateGrants, $toolCall->name, $toolCall->arguments, $projectRoot);
    }

    /**
     * The same decision for a question already framed as a
     * {@see PendingAsk} — the pumps see frames, not hook results.
     *
     * Fail-closed on the frame shape: a glob-only question (every subject a
     * directory wildcard) carries no file list, and a directory grant is only
     * ever committed through the deliberate double-press, never by the frame
     * side deciding a glob is covered.
     *
     * @param array<int, array<string, mixed>> $gateGrants
     */
    public static function coversAsk(PolicyPathGrants $policy, array $gateGrants, PendingAsk $ask, ?string $projectRoot): bool
    {
        $scope = $ask->policyScope;
        if ($scope === null || $scope['files'] === []) {
            return false;
        }

        foreach ($scope['files'] as $file) {
            if (!$policy->covers($file)) {
                return false;
            }
        }

        if ($ask->source === 'gate' || \str_contains($ask->source, PermissionGateHook::NAME)) {
            // The gate asked too. Its half is answered by an ordinary session
            // grant, or — the owner's ruling — by the same file/dir answer
            // when the tool's subject IS the path: a path-tool question and a
            // policy question about that path name the same object.
            return SessionPermissionMemo::fromGrants($gateGrants)
                    ->allows($ask->tool, $ask->arguments, $projectRoot)
                || PermissionRule::subjectArgumentName($ask->tool) === 'file_path';
        }

        return true;
    }

    /**
     * Did the gate join the question, and if so is its half answered?
     *
     * @param list<string>                 $askedBy
     * @param array<int, array<string, mixed>> $gateGrants
     */
    private static function gateHalfAnswered(array $askedBy, array $gateGrants, string $tool, array $arguments, ?string $projectRoot): bool
    {
        if (!\in_array(PermissionGateHook::NAME, $askedBy, true)) {
            return true;
        }

        if (SessionPermissionMemo::fromGrants($gateGrants)->allows($tool, $arguments, $projectRoot)) {
            return true;
        }

        return PermissionRule::subjectArgumentName($tool) === 'file_path';
    }
    /**
     * The single seam both auto-answer halves flow through: a covered
     * pattern for a question the gate put alone, or covered paths for a
     * protect-files policy question. Other hooks questions are put every
     * time, on every surface.
     */
    public static function autoAnswers(PendingAsk $ask, array $grants, ?PolicyPathGrants $policy, ?string $projectRoot): bool
    {
        return ($ask->offers(PermissionReply::Always)
                && SessionPermissionMemo::fromGrants($grants)->allows($ask->tool, $ask->arguments, $projectRoot))
            || self::coversAsk($policy ?? PolicyPathGrants::new(), $grants, $ask, $projectRoot);
    }
}
