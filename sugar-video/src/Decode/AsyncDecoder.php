<?php

declare(strict_types=1);

namespace SugarCraft\Video\Decode;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Async\ChildResult;
use SugarCraft\Async\ChildRun;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Video\AudioPlayer;
use SugarCraft\Video\Lang;
use SugarCraft\Video\Render\Mode;
use SugarCraft\Video\Source\HttpHeaders;
use SugarCraft\Video\Source\Probe;
use SugarCraft\Video\Support\FfmpegCommandBuilder;

use function React\Promise\resolve;

/**
 * Promise-shaped one-frame decoder for out-of-loop thumbnail reads (P3-3).
 *
 * {@see FfmpegDecoder::next()} bounds its pipe reads with a per-fill deadline,
 * but every read still runs ON the calling thread — a host asking for a
 * thumbnail mid-frame pays the whole spawn-and-fill synchronously. This class
 * produces the SAME geometry and the SAME argv (the public
 * {@see FfmpegDecoder::buildCommand()} seam plus an async-only `-frames:v 1`
 * cap that makes the child EXIT after the one requested frame) and the SAME
 * {@see RgbFrame} product, but drives the child through sugar-async's
 * {@see ChildRun} so nothing blocks the loop: callers get a promise.
 *
 * Timeout-ban note, spelled because it is the one law this class brushes: the budgets
 * bind a THROWAWAY DECODE CHILD, never a model path. The idle budget
 * ({@see ChildRun::withIdleTimeout()}, re-armed on every output chunk) is the
 * twin of FfmpegDecoder's per-fill deadline; the total budget is the twin of
 * the sync one-shot probe's bound. Both fire as signal-driven terminate
 * ladders INSIDE ChildRun — the promise settles from the child's own exit or
 * the ladder's reap, not from a wall-clock guess over live work.
 *
 * Every SOFT failure (short output, abnormal exit, budget overrun, spawn
 * refused at runtime) resolves NULL with one raw error_log advisory — the
 * SV-M25/025 thumbnail law: a peek at a frame must never kill the session.
 * The EAGER config gates (Windows transport, missing ffmpeg, missing local
 * source) THROW synchronously with the same Lang keys as
 * {@see FfmpegDecoder::open()}: wiring errors answer at the call site.
 *
 * Child-lifetime law: the spawn lives in sugar-async (already accounted by
 * tools/check-child-lifetimes.php). This file opens no pipes and calls no
 * proc_open — roster-neutral by construction.
 */
final class AsyncDecoder
{
    /** Total budget for one async thumbnail read — twin of the sync one-shot probe's bound. */
    public const TOTAL_BUDGET_SECONDS = 30.0;

    /** Silence budget, re-armed on every output chunk — twin of FfmpegDecoder's per-fill deadline family. */
    public const IDLE_BUDGET_SECONDS = 5.0;

    /** Output cap for the graphics (PNG) capture — twin of FfmpegDecoder's PNG buffer ceiling. */
    public const PNG_CAPTURE_CEILING = 100 * 1024 * 1024;

    /** Complete IEND chunk — the identical bytes of FfmpegDecoder's PNG end marker. */
    private const PNG_IEND = "\x00\x00\x00\x00IEND\xae\x42\x60\x82";

    /** Cell aspect for the text-mode letterbox — identical to FfmpegDecoder::CELL_ASPECT. */
    private const CELL_ASPECT = 2.0;

    /** Stderr bytes quoted into a refusal advisory — twin of FfmpegDecoder's stderr tail. */
    private const STDERR_TAIL_BYTES = 400;

    /**
     * @param ?\Closure(string,string,int,int,float,bool,int,int): list<string> $argvFactory
     *        test seam receiving (ffmpeg path, source, frame w, frame h, fps,
     *        seconds, graphics, pad h) and returning the argv to run — the
     *        production decoder passes none and builds the sync argv itself
     * @param int $cellPxW graphics modes: pixel width of one terminal cell
     * @param int $cellPxH graphics modes: pixel height of one terminal cell
     */
    private function __construct(
        private readonly ?LoopInterface $loop = null,
        private readonly ?\Closure $argvFactory = null,
        private readonly float $timeoutSeconds = self::TOTAL_BUDGET_SECONDS,
        private readonly float $idleSeconds = self::IDLE_BUDGET_SECONDS,
        private readonly int $cellPxW = 10,
        private readonly int $cellPxH = 20,
    ) {
    }

    public static function new(
        ?LoopInterface $loop = null,
        ?\Closure $argvFactory = null,
        float $timeoutSeconds = self::TOTAL_BUDGET_SECONDS,
        float $idleSeconds = self::IDLE_BUDGET_SECONDS,
        int $cellPxW = 10,
        int $cellPxH = 20,
    ): self {
        return new self($loop, $argvFactory, $timeoutSeconds, $idleSeconds, $cellPxW, $cellPxH);
    }

    /**
     * Decode the single frame at $sec from $source, off the calling thread.
     *
     * Resolves with the {@see RgbFrame} — exact bytes in text modes, the first
     * complete PNG in graphics modes — or NULL for any soft outcome, announced
     * once on the raw channel. Never rejects.
     *
     * @param array<array-key, string> $headers
     */
    public function thumbnailAsync(
        string $source,
        int $cellsW,
        int $cellsH,
        float $fps,
        ?Mode $mode = null,
        float $sec = 0.0,
        array $headers = [],
        bool $hostRestricted = false,
    ): PromiseInterface {
        if (\PHP_OS_FAMILY === 'Windows') {
            // SV-M44 twin gate: this transport shape is POSIX-only, exactly as
            // the sync decoder refuses Windows at its own boundary.
            throw new \RuntimeException(Lang::t('decoder.windows_refused'));
        }

        $sec = max(0.0, $sec);
        $graphics = $mode?->isGraphics() ?? false;

        $parsed = HttpHeaders::parse($headers);
        if (!$parsed->isEmpty() && !FfmpegDecoder::isNetworkSource($source)) {
            // Same law as FfmpegDecoder::open(): headers mean nothing to a
            // local input and ffmpeg REJECTS -headers on one — drop them to
            // the argv, announce the drop, decode anyway.
            error_log(Lang::t('header.ignored_local_source', [
                'count' => count($parsed->pairs()),
                'source' => AudioPlayer::redactCredentials($source),
            ]));
            $parsed = HttpHeaders::none();
        }

        // Geometry replica of FfmpegDecoder::open() — a thumbnail must be the
        // byte-for-byte same shape the streaming decoder would have produced,
        // or the memo the Player shares between the two paths would lie.
        if ($graphics) {
            $frameW = max(1, $cellsW * $this->cellPxW);
            $frameH = max(1, $cellsH * $this->cellPxH);
            $frameBytes = 0; // PNG frames are self-delimiting, not fixed-length
            $padH = $frameH;
        } else {
            $pack = $mode ?? Mode::HalfBlock;
            $frameW = $cellsW * $pack->colsPerCell();
            $frameH = $cellsH * $pack->rowsPerCell();
            $frameBytes = $frameW * $frameH * 3;
            $padH = max(1, (int) round($frameW * $cellsH * self::CELL_ASPECT / max(1, $cellsW)));
        }

        $ffmpegPath = Probe::ffmpeg();
        if ($ffmpegPath === null) {
            throw new \RuntimeException(Lang::t('decoder.ffmpeg_missing'));
        }

        if (!FfmpegDecoder::isNetworkSource($source) && !is_file($source)) {
            // m5 law: the path is attacker-influenced content about to reach a
            // painted exception — sweep, bound, and credential-mask it first.
            throw new \RuntimeException(Lang::t('decoder.source_missing', [
                'path' => mb_strcut(trim(Sanitize::cellValue(AudioPlayer::redactCredentials($source))), 0, 160),
            ]));
        }

        $factory = $this->argvFactory;
        $argv = $factory === null
            ? FfmpegDecoder::buildCommand(
                $ffmpegPath,
                $source,
                $frameW,
                $frameH,
                $fps,
                $sec,
                $graphics,
                $frameW,
                $padH,
                $parsed,
                $hostRestricted,
            )
            : $factory($ffmpegPath, $source, $frameW, $frameH, $fps, $sec, $graphics, $padH);

        // Insert the one-frame cap before the trailing '-' output target: the
        // child EXITS after delivering the frame, so capture closes promptly
        // instead of us slicing a live stream. This splice is the async-only
        // delta to the byte-identical sync argv. Seam-supplied argv that does
        // not end in '-' (test fakes) runs untouched.
        if ($argv !== [] && $argv[count($argv) - 1] === '-') {
            array_splice($argv, count($argv) - 1, 0, ['-frames:v', '1']);
        }

        $run = ChildRun::new($argv)
            ->withEnv(FfmpegCommandBuilder::scrubbedEnv())
            ->withTimeout($this->timeoutSeconds)
            ->withIdleTimeout($this->idleSeconds)
            ->withMaxBytes($graphics ? self::PNG_CAPTURE_CEILING : $frameBytes);

        try {
            $flight = $run->launch($this->loop ?? Loop::get());
        } catch (\Throwable $error) {
            // A spawn that cannot even start is a soft refusal here, not a
            // throw: the sync path's throw belongs to open(), and an async
            // caller is by definition mid-frame where an exception is fatal.
            self::refuse($sec, 'spawn failed: ' . $error->getMessage());

            return resolve(null);
        }

        return $flight->then(
            fn (ChildResult $result): ?RgbFrame => $this->capture($result, $graphics, $frameBytes, $frameW, $frameH, $sec),
            static function (\Throwable $error) use ($sec): ?RgbFrame {
                self::refuse($sec, 'decode child failed: ' . $error->getMessage());

                return null;
            },
        );
    }

    /**
     * Map a finished capture to a frame or an advisory null. Complete bytes
     * win even when the child was later reaped by a budget — the sync path
     * also answers as soon as the frame is whole, never waiting on exit.
     */
    private function capture(ChildResult $result, bool $graphics, int $frameBytes, int $frameW, int $frameH, float $sec): ?RgbFrame
    {
        if ($graphics) {
            $end = strpos($result->stdout, self::PNG_IEND);
            if ($end !== false) {
                return new RgbFrame('', $frameW, $frameH, substr($result->stdout, 0, $end + strlen(self::PNG_IEND)));
            }
        } elseif (strlen($result->stdout) >= $frameBytes && $result->droppedBytes === 0) {
            return new RgbFrame(substr($result->stdout, 0, $frameBytes), $frameW, $frameH);
        }

        if ($result->timedOut()) {
            self::refuse($sec, "decode budgets fired (idle {$this->idleSeconds}s silence / total {$this->timeoutSeconds}s wall)");
        } elseif ($result->cancelled()) {
            self::refuse($sec, 'decode was cancelled');
        } elseif ($result->truncated()) {
            // The capture cap dropped bytes: the buffer is NOT the frame.
            self::refuse($sec, 'capture ceiling dropped ' . $result->droppedBytes . ' bytes');
        } else {
            // Short output means the source has no frame at this position (or
            // the child died mid-write): the sync path answers null for this
            // shape too, so the async twin must not hand back a ragged buffer
            // a renderer would pad into garbage.
            $detail = $result->stderr === '' ? '' : ': ' . mb_strcut(trim(Sanitize::untrusted($result->stderr)), 0, self::STDERR_TAIL_BYTES);
            self::refuse($sec, 'no complete frame arrived (exit '
                . ($result->exitCode === null ? '?' : (string) $result->exitCode) . ')' . $detail);
        }

        return null;
    }

    /**
     * One raw-channel advisory line — the async twin of the sync path's
     * announceThumbnailFailure. Async refusals announce, never throw.
     */
    private static function refuse(float $sec, string $reason): void
    {
        error_log('sugar-video: async thumbnail at ' . $sec . 's refused: ' . trim(Sanitize::untrusted($reason)));
    }
}
