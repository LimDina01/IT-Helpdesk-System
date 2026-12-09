<script>
if (!window.__cbvhVoiceEngine) {
    window.__cbvhVoiceEngine = {
        ctx: null,
        activePlayer: null,
        getContext() {
            if (!this.ctx) {
                const AC = window.AudioContext || window.webkitAudioContext;
                if (AC) this.ctx = new AC();
            }
            if (this.ctx && this.ctx.state === 'suspended') {
                this.ctx.resume().catch(() => {});
            }
            return this.ctx;
        },
        stopOthers(current) {
            if (this.activePlayer && this.activePlayer !== current) {
                try {
                    this.activePlayer.pause();
                } catch (e) {}
            }
            document.querySelectorAll('audio').forEach(el => {
                if (!el.paused) el.pause();
            });
            this.activePlayer = current;
        }
    };
}

if (!window.cbvhVoicePlayer) {
    window.cbvhVoicePlayer = function (initialSrc) {
        return {
            srcUrl: initialSrc || '',
            playing: false,
            loadingAudio: false,
            scrubbing: false,
            wasPlayingBeforeScrub: false,
            dragMoved: false,
            dragStartX: 0,
            audioBuffer: null,
            sourceNode: null,
            fallbackBlobUrl: null,
            loadPromise: null,
            current: 0,
            duration: 0,
            startCtxTime: 0,
            startOffset: 0,
            tickTimer: null,
            speed: 1,
            speeds: [1, 1.5, 2, 0.5],
            bars: [35, 65, 45, 85, 55, 95, 70, 40, 80, 60, 90, 50, 75, 45, 85, 65, 40, 70, 50, 35],

            init() {
                if (this.srcUrl) {
                    this.loadAudio();
                }
            },

            destroy() {
                this.stopSourceNode();
                this.stopTicker();
                if (this.fallbackBlobUrl) {
                    try { URL.revokeObjectURL(this.fallbackBlobUrl); } catch (e) {}
                }
            },

            fmt(s) {
                if (!isFinite(s) || s <= 0) return '0:00';
                const m = Math.floor(s / 60);
                const sec = Math.floor(s % 60);
                return m + ':' + String(sec).padStart(2, '0');
            },

            loadAudio(url) {
                if (url) this.srcUrl = url;
                if (this.audioBuffer || this.fallbackBlobUrl) return Promise.resolve(true);
                if (this.loadPromise) return this.loadPromise;
                if (!this.srcUrl) return Promise.resolve(false);

                this.loadingAudio = true;
                this.loadPromise = fetch(this.srcUrl, { credentials: 'same-origin' })
                    .then(async res => {
                        if (!res.ok) throw new Error('HTTP ' + res.status);
                        const contentType = res.headers.get('content-type') || 'audio/mp4';
                        const buf = await res.arrayBuffer();
                        return { buf, contentType };
                    })
                    .then(async ({ buf, contentType }) => {
                        // Reuse the single shared AudioContext to avoid hitting iOS Safari's AudioContext limit
                        const decoderCtx = window.__cbvhVoiceEngine.getContext();
                        if (decoderCtx) {
                            try {
                                const decoded = await decoderCtx.decodeAudioData(buf.slice(0));
                                this.audioBuffer = decoded;
                                if (decoded && isFinite(decoded.duration) && decoded.duration > 0) {
                                    this.duration = decoded.duration;
                                }
                                this.loadingAudio = false;
                                return true;
                            } catch (decodeErr) {
                                // Fall through to HTML5 audio fallback if codec unsupported by decodeAudioData
                            }
                        }

                        const blob = new Blob([buf], { type: contentType });
                        this.fallbackBlobUrl = URL.createObjectURL(blob);
                        const a = this.$refs.audio;
                        if (a) {
                            a.src = this.fallbackBlobUrl;
                            a.load();
                        }
                        this.loadingAudio = false;
                        return true;
                    })
                    .catch(() => {
                        this.loadingAudio = false;
                        this.loadPromise = null;
                        return false;
                    });

                return this.loadPromise;
            },

            stopSourceNode() {
                if (this.sourceNode) {
                    try {
                        this.sourceNode.onended = null;
                        this.sourceNode.stop();
                        this.sourceNode.disconnect();
                    } catch (e) {}
                    this.sourceNode = null;
                }
            },

            stopTicker() {
                if (this.tickTimer) {
                    clearInterval(this.tickTimer);
                    this.tickTimer = null;
                }
            },

            startTicker() {
                this.stopTicker();
                const ctx = window.__cbvhVoiceEngine.getContext();
                if (!ctx) return;
                this.tickTimer = setInterval(() => {
                    if (!this.playing || this.scrubbing) return;
                    const elapsed = (ctx.currentTime - this.startCtxTime) * this.speed;
                    const pos = this.startOffset + elapsed;
                    if (this.duration > 0 && pos >= this.duration) {
                        this.current = 0;
                        this.playing = false;
                        this.stopSourceNode();
                        this.stopTicker();
                    } else {
                        this.current = Math.max(0, pos);
                    }
                }, 40);
            },

            async playFrom(offset) {
                window.__cbvhVoiceEngine.stopOthers(this);
                const ctx = window.__cbvhVoiceEngine.getContext();

                if (!this.audioBuffer && !this.fallbackBlobUrl) {
                    const ok = await this.loadAudio();
                    if (!ok) return;
                }

                if (this.audioBuffer && ctx) {
                    if (ctx.state === 'suspended') {
                        await ctx.resume().catch(() => {});
                    }
                    this.stopSourceNode();
                    const dur = this.duration > 0 ? this.duration : this.audioBuffer.duration;
                    const safeOffset = Math.max(0, Math.min(offset, Math.max(0, dur - 0.02)));
                    const src = ctx.createBufferSource();
                    src.buffer = this.audioBuffer;
                    src.playbackRate.value = this.speed;
                    src.connect(ctx.destination);

                    this.startOffset = safeOffset;
                    this.startCtxTime = ctx.currentTime;
                    this.current = safeOffset;
                    this.playing = true;
                    this.sourceNode = src;

                    src.onended = () => {
                        if (this.sourceNode === src && this.playing && !this.scrubbing) {
                            this.playing = false;
                            this.current = 0;
                            this.sourceNode = null;
                            this.stopTicker();
                        }
                    };

                    src.start(0, safeOffset);
                    this.startTicker();
                    return;
                }

                // Fallback HTMLAudioElement
                const a = this.$refs.audio;
                if (a && this.fallbackBlobUrl) {
                    if (isFinite(this.duration) && this.duration > 0) {
                        try { a.currentTime = offset; } catch (e) {}
                    }
                    a.playbackRate = this.speed;
                    a.play().catch(() => {});
                }
            },

            pause() {
                const ctx = window.__cbvhVoiceEngine.getContext();
                if (this.playing && this.audioBuffer && ctx) {
                    const elapsed = (ctx.currentTime - this.startCtxTime) * this.speed;
                    this.current = Math.max(0, Math.min(this.duration, this.startOffset + elapsed));
                }
                this.playing = false;
                this.stopSourceNode();
                this.stopTicker();

                const a = this.$refs.audio;
                if (a && !a.paused) {
                    a.pause();
                }
            },

            async toggle(url) {
                if (url) this.srcUrl = url;
                window.__cbvhVoiceEngine.getContext();
                if (this.loadingAudio) return;

                if (this.playing) {
                    this.pause();
                    return;
                }

                const resumeAt = (this.duration > 0 && this.current >= this.duration - 0.05) ? 0 : this.current;
                await this.playFrom(resumeAt);
            },

            cycleSpeed() {
                const idx = this.speeds.indexOf(this.speed);
                this.speed = this.speeds[(idx + 1) % this.speeds.length];
                const ctx = window.__cbvhVoiceEngine.getContext();

                if (this.playing && this.sourceNode && ctx) {
                    const elapsed = (ctx.currentTime - this.startCtxTime) * this.sourceNode.playbackRate.value;
                    this.startOffset = Math.max(0, Math.min(this.duration, this.startOffset + elapsed));
                    this.startCtxTime = ctx.currentTime;
                    this.current = this.startOffset;
                    this.sourceNode.playbackRate.value = this.speed;
                } else if (this.$refs.audio) {
                    this.$refs.audio.playbackRate = this.speed;
                }
            },

            ratioFromEvent(e, el) {
                const rect = el.getBoundingClientRect();
                if (!rect.width) return 0;
                return Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
            },

            async startScrub(e, url) {
                if (url) this.srcUrl = url;
                window.__cbvhVoiceEngine.getContext();
                if (this.loadingAudio) return;

                const el = e.currentTarget;
                const ratio = this.ratioFromEvent(e, el);

                if (!this.audioBuffer && !this.fallbackBlobUrl) {
                    const ok = await this.loadAudio();
                    if (!ok || this.duration <= 0) return;
                    await this.playFrom(ratio * this.duration);
                    return;
                }

                if (!isFinite(this.duration) || this.duration <= 0) return;

                this.wasPlayingBeforeScrub = this.playing;
                if (this.playing) {
                    this.pause();
                }

                this.scrubbing = true;
                this.dragMoved = false;
                this.dragStartX = e.clientX;
                try { el.setPointerCapture?.(e.pointerId); } catch (err) {}
                this.current = ratio * this.duration;
            },

            moveScrub(e) {
                if (!this.scrubbing || !isFinite(this.duration) || this.duration <= 0) return;
                if (Math.abs(e.clientX - this.dragStartX) > 4) {
                    this.dragMoved = true;
                }
                this.current = this.ratioFromEvent(e, e.currentTarget) * this.duration;
            },

            async endScrub() {
                if (!this.scrubbing) return;
                this.scrubbing = false;

                if (this.wasPlayingBeforeScrub || !this.dragMoved) {
                    await this.playFrom(this.current);
                }
            }
        };
    };
}
</script>