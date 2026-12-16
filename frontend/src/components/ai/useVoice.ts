'use client';

import { useCallback, useEffect, useRef, useState } from 'react';

// ───────────── Enregistrement d'un message vocal (comme WhatsApp) ─────────────

const MAX_SECONDS = 90;
// Chrome/Firefox : webm/ogg opus ; Safari : mp4 (AAC)
const MIME_TYPES = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4', 'audio/webm'];

export type RecorderState = 'idle' | 'recording' | 'unsupported' | 'denied';

// Gemini ne lit pas le WebM (format d'enregistrement de Chrome) : on convertit l'enregistrement
// en WAV mono 16 kHz, accepté partout et largement suffisant pour la voix (~32 Ko par seconde).
const WAV_RATE = 16_000;

async function toWav(recording: Blob): Promise<Blob> {
  const AudioCtx = window.AudioContext ?? (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
  const ctx = new AudioCtx();
  try {
    const decoded = await ctx.decodeAudioData(await recording.arrayBuffer());
    const offline = new OfflineAudioContext(1, Math.ceil(decoded.duration * WAV_RATE), WAV_RATE);
    const source = offline.createBufferSource();
    source.buffer = decoded;
    source.connect(offline.destination);
    source.start();
    const samples = (await offline.startRendering()).getChannelData(0);

    const buffer = new ArrayBuffer(44 + samples.length * 2);
    const view = new DataView(buffer);
    const text = (offset: number, value: string) => [...value].forEach((c, i) => view.setUint8(offset + i, c.charCodeAt(0)));
    text(0, 'RIFF'); view.setUint32(4, 36 + samples.length * 2, true); text(8, 'WAVE');
    text(12, 'fmt '); view.setUint32(16, 16, true); view.setUint16(20, 1, true); view.setUint16(22, 1, true);
    view.setUint32(24, WAV_RATE, true); view.setUint32(28, WAV_RATE * 2, true); view.setUint16(32, 2, true); view.setUint16(34, 16, true);
    text(36, 'data'); view.setUint32(40, samples.length * 2, true);
    samples.forEach((s, i) => view.setInt16(44 + i * 2, Math.max(-1, Math.min(1, s)) * 0x7fff, true));

    return new Blob([buffer], { type: 'audio/wav' });
  } finally {
    ctx.close().catch(() => {});
  }
}

export function useVoiceRecorder(onRecorded: (audio: Blob) => void) {
  const [state, setState] = useState<RecorderState>('idle');
  const [seconds, setSeconds] = useState(0);
  const recorder = useRef<MediaRecorder | null>(null);
  const chunks = useRef<Blob[]>([]);
  const cancelled = useRef(false);
  const timer = useRef<ReturnType<typeof setInterval> | null>(null);
  const startedAt = useRef(0);
  // Toujours la dernière version du callback (évite une fermeture périmée)
  const onRecordedRef = useRef(onRecorded);
  useEffect(() => { onRecordedRef.current = onRecorded; }, [onRecorded]);

  const supported = typeof window !== 'undefined' && !!navigator.mediaDevices?.getUserMedia && typeof MediaRecorder !== 'undefined';

  const cleanup = useCallback(() => {
    if (timer.current) clearInterval(timer.current);
    timer.current = null;
    recorder.current?.stream.getTracks().forEach((t) => t.stop());
    recorder.current = null;
    setSeconds(0);
    setState('idle');
  }, []);

  const stop = useCallback((send: boolean) => {
    cancelled.current = !send;
    if (recorder.current?.state === 'recording') recorder.current.stop();
    else cleanup();
  }, [cleanup]);

  const start = useCallback(async () => {
    if (!supported) {
      setState('unsupported');
      return;
    }
    if (recorder.current) return;
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
      const mimeType = MIME_TYPES.find((m) => MediaRecorder.isTypeSupported(m));
      const rec = new MediaRecorder(stream, mimeType ? { mimeType, audioBitsPerSecond: 32_000 } : undefined);
      chunks.current = [];
      cancelled.current = false;
      rec.ondataavailable = (e) => { if (e.data.size) chunks.current.push(e.data); };
      rec.onstop = () => {
        const tooShort = Date.now() - startedAt.current < 700;
        const blob = new Blob(chunks.current, { type: rec.mimeType || 'audio/webm' });
        cleanup();
        if (cancelled.current || tooShort || !blob.size) return;
        // Conversion en WAV ; si le navigateur n'y arrive pas, on envoie l'original
        toWav(blob).then((wav) => onRecordedRef.current(wav), () => onRecordedRef.current(blob));
      };
      recorder.current = rec;
      startedAt.current = Date.now();
      rec.start(250);
      setState('recording');
      timer.current = setInterval(() => {
        const s = Math.floor((Date.now() - startedAt.current) / 1000);
        setSeconds(s);
        if (s >= MAX_SECONDS) stop(true); // durée max atteinte : envoi automatique
      }, 250);
    } catch {
      setState('denied');
    }
  }, [supported, cleanup, stop]);

  // Fermeture du panneau ou changement de page pendant l'enregistrement : on annule
  useEffect(() => () => {
    cancelled.current = true;
    if (recorder.current?.state === 'recording') recorder.current.stop();
  }, []);

  return { state, seconds, start, stop, supported };
}

// ───────────── Lecture à voix haute des réponses ─────────────

// Texte lisible : sans Markdown ni émojis
const plainText = (md: string) => md.replace(/\*\*/g, '').replace(/^\s*[-*•]\s+/gm, '').replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/gu, '');

export function useSpeech() {
  const [speakingId, setSpeakingId] = useState<string | null>(null);
  const supported = typeof window !== 'undefined' && 'speechSynthesis' in window;

  const stopSpeaking = useCallback(() => {
    if (supported) window.speechSynthesis.cancel();
    setSpeakingId(null);
  }, [supported]);

  const speak = useCallback((id: string, text: string) => {
    if (!supported) return;
    window.speechSynthesis.cancel();
    const arabic = /[؀-ۿ]/.test(text);
    const utterance = new SpeechSynthesisUtterance(plainText(text));
    utterance.lang = arabic ? 'ar-MA' : 'fr-FR';
    // Meilleure voix installée pour la langue (ar-MA, sinon une autre voix arabe…)
    const voices = window.speechSynthesis.getVoices();
    utterance.voice = voices.find((v) => v.lang === utterance.lang)
      ?? voices.find((v) => v.lang.startsWith(arabic ? 'ar' : 'fr'))
      ?? null;
    utterance.rate = arabic ? 0.95 : 1;
    utterance.onend = () => setSpeakingId(null);
    utterance.onerror = () => setSpeakingId(null);
    setSpeakingId(id);
    window.speechSynthesis.speak(utterance);
  }, [supported]);

  useEffect(() => () => { if (supported) window.speechSynthesis.cancel(); }, [supported]);

  return { speak, stopSpeaking, speakingId, supported };
}
