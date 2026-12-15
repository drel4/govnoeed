/**
 * Voice posts.
 *
 * Records from the microphone with MediaRecorder, uploads the blob to /voice/upload and
 * inserts the resulting attachment into the composer the same way the other attachment
 * pickers do (a `.post-vertical > .vertical-attachment[data-type=voice]` node), so the
 * regular form serialisation and drag/drop handling keep working untouched.
 *
 * The dialog deliberately reuses the classic OpenVK message box markup instead of
 * introducing a new visual language; colouring comes from the stylesheet, which means the
 * Midnight themepack can restyle it through its own `stylesheet.css`.
 */
u(document).on("click", "#__voiceAttachment", (e) => {
    const form = e.target.closest("#write")
    if (!form) {
        return
    }

    if (!navigator.mediaDevices || !window.MediaRecorder) {
        fastError(tr("voice_not_supported"))
        return
    }

    startVoicePostComposer(form)
})

function startVoicePostComposer(form) {
    const MAX_SECONDS = 180
    let stream = null
    let recorder = null
    let chunks = []
    let startedAt = 0
    let timerId = null
    let elapsed = 0
    let cancelled = false
    let levelTimer = null
    let levelCtx = null
    let recordedPeak = () => 0

    const msg = new CMessageBox({
        title: tr("voice_post"),
        body: `
            <div class="voice-composer">
                <div class="voice-composer-hint">${tr("voice_hint")}</div>
                <div class="voice-composer-state">
                    <span class="voice-composer-dot"></span>
                    <span class="voice-composer-timer">00:00</span>
                    <span class="voice-composer-level"></span>
                </div>
                <div class="voice-composer-actions">
                    <a class="button voice-composer-record">${tr("voice_record")}</a>
                    <a class="button voice-composer-stop" style="display:none">${tr("voice_stop")}</a>
                    <a class="button voice-composer-review" style="display:none">${tr("voice_review")}</a>
                </div>
                <audio class="voice-composer-preview" controls style="display:none"></audio>
            </div>
        `,
        buttons: [tr("cancel")],
        callbacks: [() => { closeComposer() }],
        close_on_buttons: false,
        warn_on_exit: false
    })

    if (!msg) {
        return
    }

    const node = msg.getNode()
    node.attr("style", "width: 420px;")
    node.find(".ovk-diag-body").attr("style", "padding: 12px;")

    const timeLabel = node.find(".voice-composer-timer")
    const levelLabel = node.find(".voice-composer-level")
    const recordBtn = node.find(".voice-composer-record")
    const stopBtn   = node.find(".voice-composer-stop")
    const reviewBtn = node.find(".voice-composer-review")
    const preview   = node.find(".voice-composer-preview")
    const state     = node.find(".voice-composer-state")

    function fmt(seconds) {
        const m = Math.floor(seconds / 60).toString().padStart(2, "0")
        const s = Math.floor(seconds % 60).toString().padStart(2, "0")
        return `${m}:${s}`
    }

    function cleanup() {
        if (timerId) {
            clearInterval(timerId)
            timerId = null
        }
        if (levelTimer) {
            clearInterval(levelTimer)
            levelTimer = null
        }
        if (levelCtx) {
            try { levelCtx.close() } catch (e) {}
            levelCtx = null
        }
        if (recorder && recorder.state !== "inactive") {
            try { recorder.stop() } catch (e) {}
        }
        if (stream) {
            stream.getTracks().forEach(track => track.stop())
            stream = null
        }
        // The indicator only ever warns about silence, so it must be cleared whenever
        // recording stops - otherwise it stays on screen for the rest of the dialog.
        levelLabel.nodes[0].textContent = ""
        levelLabel.removeClass("is-silent")
    }

    // Single place that tears the dialog down, used by the Cancel button and by the
    // normal close path, so the microphone is always released.
    function closeComposer() {
        cancelled = true
        cleanup()
        msg.close()
    }

    msg._voiceCleanup = cleanup

    recordBtn.on("click", async () => {
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true,
                }
            })
        } catch (err) {
            fastError(tr("voice_mic_denied"))
            return
        }

        // A track can be handed over already muted (wrong input device, hardware mute,
        // or a browser that needs an explicit enable). Warn instead of silently
        // producing a file full of digital silence.
        const track = stream.getAudioTracks()[0]
        if (track && track.muted) {
            fastError(tr("voice_mic_muted"))
        }

        chunks = []
        elapsed = 0
        recordBtn.attr("style", "display:none")
        stopBtn.attr("style", "")
        preview.attr("style", "display:none")
        reviewBtn.attr("style", "display:none")
        state.addClass("is-recording")

        // Watch the input level so a dead microphone is obvious while recording. The
        // indicator only appears when nothing is being picked up; once sound arrives it
        // disappears, so a working microphone shows no extra chrome.
        let peak = 0
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)()
            const source = ctx.createMediaStreamSource(stream)
            const analyser = ctx.createAnalyser()
            analyser.fftSize = 1024
            source.connect(analyser)
            const buf = new Uint8Array(analyser.fftSize)
            levelTimer = setInterval(() => {
                analyser.getByteTimeDomainData(buf)
                let max = 0
                for (let i = 0; i < buf.length; i++) {
                    max = Math.max(max, Math.abs(buf[i] - 128))
                }
                peak = Math.max(peak, max)
                const silent = max <= 3
                levelLabel.nodes[0].textContent = silent ? tr("voice_level_silent") : ""
                levelLabel.toggleClass("is-silent", silent)
            }, 200)
            levelCtx = ctx
        } catch (err) {
            // Level metering is a nicety; recording still works without it.
            console.warn("voice level meter unavailable:", err)
        }
        recordedPeak = () => peak

        let mime = ""
        for (const candidate of ["audio/webm;codecs=opus", "audio/webm", "audio/ogg;codecs=opus", "audio/mp4"]) {
            if (window.MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(candidate)) {
                mime = candidate
                break
            }
        }

        try {
            recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined)
        } catch (err) {
            fastError(tr("voice_not_supported"))
            cleanup()
            return
        }

        recorder.ondataavailable = ev => {
            if (ev.data && ev.data.size > 0) {
                chunks.push(ev.data)
            }
        }

        recorder.onstop = () => {
            state.removeClass("is-recording")
            stopBtn.attr("style", "display:none")
            recordBtn.attr("style", "")

            // Stop metering and clear the silence warning as soon as recording ends.
            if (levelTimer) {
                clearInterval(levelTimer)
                levelTimer = null
            }
            if (levelCtx) {
                try { levelCtx.close() } catch (e) {}
                levelCtx = null
            }
            levelLabel.nodes[0].textContent = ""
            levelLabel.removeClass("is-silent")

            if (cancelled || chunks.length === 0) {
                return
            }

            const blob = new Blob(chunks, { type: recorder.mimeType || "audio/webm" })
            if (blob.size < 512) {
                fastError(tr("voice_too_short"))
                return
            }

            // Refuse to attach a recording that captured no signal: it would upload as a
            // file of digital silence, which looks like broken playback later on.
            if (recordedPeak() <= 3) {
                fastError(tr("voice_no_signal"))
                recordBtn.nodes[0].textContent = tr("voice_record")
                return
            }

            // Some browsers (notably older Firefox) refuse to play back a blob whose
            // WebM container lacks a duration; the preview is only a convenience, so a
            // failure here must not block attaching the recording.
            const previewNode = preview.nodes[0]
            previewNode.src = URL.createObjectURL(blob)
            previewNode.load()
            preview.attr("style", "")
            reviewBtn.attr("style", "")
            reviewBtn.nodes[0].__blob = blob
            recordBtn.nodes[0].textContent = tr("voice_rerecord")
        }

        recorder.start()
        startedAt = Date.now()
        timerId = setInterval(() => {
            elapsed = Math.round((Date.now() - startedAt) / 1000)
            timeLabel.nodes[0].textContent = fmt(elapsed)
            if (elapsed >= MAX_SECONDS) {
                stopBtn.nodes[0].click()
            }
        }, 250)
    })

    stopBtn.on("click", () => {
        if (timerId) {
            clearInterval(timerId)
            timerId = null
        }
        if (recorder && recorder.state !== "inactive") {
            recorder.stop()
        }
        if (stream) {
            stream.getTracks().forEach(track => track.stop())
            stream = null
        }
    })

    reviewBtn.on("click", async () => {
        const blob = reviewBtn.nodes[0].__blob
        if (!blob) {
            return
        }

        reviewBtn.attr("style", "display:none")
        const fd = new FormData()
        fd.append("voice", blob, "voice.webm")
        fd.append("duration", String(elapsed))
        fd.append("hash", form.querySelector("input[name='hash']").value)

        let payload = null
        try {
            const response = await fetch("/voice/upload", {
                method: "POST",
                body: fd,
                credentials: "same-origin"
            })
            payload = await response.json()
        } catch (err) {
            fastError(tr("voice_upload_failed"))
            reviewBtn.attr("style", "")
            return
        }

        if (!payload || payload.error) {
            fastError((payload && payload.error && payload.error.error_msg) || tr("voice_upload_failed"))
            reviewBtn.attr("style", "")
            return
        }

        const duration = payload.duration || elapsed
        u(form).find(".post-vertical").append(`
            <div class="vertical-attachment upload-item" data-type="voice" data-id="${payload.id}">
                <div class="vertical-attachment-content" draggable="false">
                    <div class="voice-post" data-length="${duration}">
                        <audio class="voice-post-audio" controls preload="metadata" src="${payload.url || ""}"></audio>
                        <button type="button" class="voice-post-toggle" aria-label="${tr("voice_play")}">
                            <svg class="voice-post-icon-play" viewBox="0 0 16 16" aria-hidden="true"><path d="M4 2.5v11l9-5.5z"/></svg>
                            <svg class="voice-post-icon-pause" viewBox="0 0 16 16" aria-hidden="true"><path d="M4 2.5h3v11H4zM9 2.5h3v11H9z"/></svg>
                        </button>
                        <div class="voice-post-meta">
                            <span class="voice-post-title">${tr("voice")}</span>
                            <div class="voice-post-seek" role="slider" tabindex="0" aria-label="${tr("voice_seek")}" aria-valuemin="0" aria-valuemax="${duration}" aria-valuenow="0">
                                <div class="voice-post-seek-track">
                                    <div class="voice-post-seek-buffer"></div>
                                    <div class="voice-post-seek-progress"></div>
                                    <div class="voice-post-seek-knob"></div>
                                </div>
                            </div>
                            <span class="voice-post-length" data-length="${duration}">${fmt(duration)}</span>
                        </div>
                    </div>
                </div>
                <div class="vertical-attachment-remove">
                    <div id="small_remove_button"></div>
                </div>
            </div>
        `)

        cleanup()
        msg.close()
    })

    // Any close path (X button, Escape, Cancel) must release the microphone and stop the
    // level meter. The Cancel button routes through closeComposer() above.
    const originalClose = msg.close.bind(msg)
    msg.close = () => {
        cancelled = true
        cleanup()
        originalClose()
    }
}

/* Inline playback for rendered voice posts (feeds, comments, wall).
   The whole card is the control: a 28px button was too small a target and users
   naturally click the track/title. */
u(document).on("click", ".voice-post", (e) => {
    if (e.target.closest("a:not(.voice-post-toggle), button:not(.voice-post-toggle)")) {
        return
    }

    const wrapper = u(e.target).closest(".voice-post")
    const audio = wrapper.find("audio.voice-post-audio").nodes[0]

    if (!audio) {
        return
    }

    e.preventDefault()

    // Pause any other voice post that is currently playing.
    document.querySelectorAll("audio.voice-post-audio").forEach(other => {
        if (other !== audio && !other.paused) {
            other.pause()
        }
    })

    if (audio.paused) {
        audio.play().then(() => {
            wrapper.addClass("is-playing")
        }).catch((err) => {
            console.error("voice post playback failed:", err, audio.currentSrc || audio.src)
            fastError(tr("voice_play_failed"))
        })
    } else {
        audio.pause()
        wrapper.removeClass("is-playing")
    }
})

// Tabbing to the card and pressing Enter/Space does the same thing.
u(document).on("keydown", ".voice-post-toggle", (e) => {
    if (e.key === "Enter" || e.key === " ") {
        e.preventDefault()
        u(e.target).closest(".voice-post").nodes[0].click()
    }
})

/* ---- seek bar ---- */

function voiceSeekRatio(seek, clientX) {
    const track = seek.find(".voice-post-seek-track").nodes[0]
    if (!track) {
        return 0
    }
    const rect = track.getBoundingClientRect()
    if (rect.width <= 0) {
        return 0
    }
    return Math.min(1, Math.max(0, (clientX - rect.left) / rect.width))
}

function voiceSeekTo(seek, ratio) {
    const card = u(seek).closest(".voice-post")
    const audio = card.find("audio.voice-post-audio").nodes[0]
    if (!audio || !isFinite(audio.duration) || audio.duration <= 0) {
        return
    }
    audio.currentTime = ratio * audio.duration
    voicePaintProgress(card.nodes[0], ratio)
}

function voicePaintProgress(card, ratio) {
    const progress = card.querySelector(".voice-post-seek-progress")
    const knob = card.querySelector(".voice-post-seek-knob")
    const slider = card.querySelector(".voice-post-seek")
    if (progress) {
        progress.style.width = (ratio * 100) + "%"
    }
    if (knob) {
        knob.style.left = (ratio * 100) + "%"
    }
    if (slider) {
        slider.setAttribute("aria-valuenow", String(Math.round(ratio * (Number(card.dataset.length) || 0))))
    }
}

u(document).on("pointerdown", ".voice-post-seek", (e) => {
    const seek = u(e.target).closest(".voice-post-seek")
    const card = seek.closest(".voice-post")
    const audio = card.find("audio.voice-post-audio").nodes[0]
    if (!audio) {
        return
    }

    e.preventDefault()
    e.stopPropagation()

    const drag = (ev) => voiceSeekTo(seek, voiceSeekRatio(seek, ev.clientX))
    drag(e)

    const move = (ev) => drag(ev)
    const up = () => {
        document.removeEventListener("pointermove", move)
        document.removeEventListener("pointerup", up)
    }
    document.addEventListener("pointermove", move)
    document.addEventListener("pointerup", up)
})

u(document).on("keydown", ".voice-post-seek", (e) => {
    const seek = u(e.target).closest(".voice-post-seek")
    const card = seek.closest(".voice-post")
    const audio = card.find("audio.voice-post-audio").nodes[0]
    if (!audio || !isFinite(audio.duration) || audio.duration <= 0) {
        return
    }

    const step = e.shiftKey ? 10 : 5
    let handled = true
    switch (e.key) {
        case "ArrowRight": audio.currentTime = Math.min(audio.duration, audio.currentTime + step); break
        case "ArrowLeft":  audio.currentTime = Math.max(0, audio.currentTime - step); break
        case "Home":       audio.currentTime = 0; break
        case "End":        audio.currentTime = audio.duration; break
        default: handled = false
    }
    if (handled) {
        e.preventDefault()
        e.stopPropagation()
        voicePaintProgress(card.nodes[0], audio.currentTime / audio.duration)
    }
})

/* ---- media state ----
   Media events (play/pause/ended) do NOT bubble, so a delegated listener on document
   never sees them. Capture phase does, which keeps this working for clips inserted
   later by the feed/AJAX without binding per-element handlers. */

function voiceCardOf(target) {
    if (!target || !target.classList || !target.classList.contains("voice-post-audio")) {
        return null
    }
    return target.closest(".voice-post")
}

document.addEventListener("play", (e) => {
    const card = voiceCardOf(e.target)
    if (card) card.classList.add("is-playing")
}, true)

const voiceStopped = (e) => {
    const card = voiceCardOf(e.target)
    if (card) card.classList.remove("is-playing")
}
document.addEventListener("pause", voiceStopped, true)
document.addEventListener("ended", voiceStopped, true)

// Progress + buffered bar.
document.addEventListener("timeupdate", (e) => {
    const card = voiceCardOf(e.target)
    if (!card) {
        return
    }
    const audio = e.target
    // Once a clip has ended the playhead sits at the end; keep the bar at zero so the
    // next click starts from a clean state instead of looking mid-playback.
    if (audio.ended) {
        return
    }
    if (isFinite(audio.duration) && audio.duration > 0) {
        voicePaintProgress(card, audio.currentTime / audio.duration)
    }
    const length = card.querySelector(".voice-post-length")
    if (length && card.classList.contains("is-playing")) {
        length.textContent = fmtTime(audio.currentTime)
    }
}, true)

document.addEventListener("progress", (e) => {
    const card = voiceCardOf(e.target)
    if (!card) {
        return
    }
    const audio = e.target
    const buffer = card.querySelector(".voice-post-seek-buffer")
    if (buffer && audio.buffered.length && isFinite(audio.duration) && audio.duration > 0) {
        buffer.style.width = (audio.buffered.end(audio.buffered.length - 1) / audio.duration * 100) + "%"
    }
}, true)

// Restore the total duration label and rewind the bar once playback stops.
document.addEventListener("ended", (e) => {
    const card = voiceCardOf(e.target)
    if (!card) {
        return
    }
    const length = card.querySelector(".voice-post-length")
    const total = card.dataset.length
    if (length && total) {
        length.textContent = fmtTime(Number(total))
    }
    voicePaintProgress(card, 0)
}, true)

// A manual pause keeps the playhead where it is, so the bar stays put; only a finished
// clip rewinds. This mirrors how the music player behaves.