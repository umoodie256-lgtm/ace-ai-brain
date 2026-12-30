# ace-ai-brain — NIA, Ace Promotions' voice assistant

NIA (Natural Intelligence Assistant, "NEE-yah") answers visitors on acepromotionsgroup.com by voice or text, and passes interested visitors to the Ace team with their consent. Built on Alibaba Cloud Model Studio, US (Virginia) region.

```
Browser widget (WordPress)  ──►  NIA voice server (built into WordPress, or Node)  ──►  Alibaba Cloud Model Studio
  mic / text / audio out          reads /brain, keeps session      qwen3-asr-flash  (speech to text, native API)
                                  calls save_lead tool             qwen-plus        (chat brain, OpenAI-compatible)
                                       │                           voice out: browser voice, or Deepgram / Qwen TTS
                                       ▼
                              WordPress /wp-json/nia/v1/lead  → table nia_leads + email
```

## Folders
- `brain/` — the AI's knowledge. Edit these Markdown files to change what NIA says; restart the server to reload.
  - `persona.md`, `call-flow.md`, `guardrails.md`, `knowledge/*.md`
- `server/` — Node 20+ server, no dependencies. `npm test` runs 8 tests (including a full mock end-to-end run).
- `wordpress/nia-voice.php` — widget, settings page (Settings > NIA Voice), lead endpoint and table.

## Set up (built-in, recommended for shared hosting)
Since Dec 2026 `wordpress/nia-voice.php` contains the whole voice server in PHP, so NIA runs inside WordPress with no Node server. The widget calls `/wp-json/nia/v1/api/start`, `/api/turn` and `/api/tts` on the site itself, and leads go straight into the `nia_leads` table.
1. **Model Studio key.** Create a workspace and API key in Model Studio, US (Virginia) region. Keys do not work across regions. Never commit it.
2. **WordPress.** Settings > NIA Voice: choose "On this website", paste the key, check the model names, pick a voice (browser voice, Deepgram or Qwen), Save, then click **Test Alibaba connection**. Keys can instead be defined in `wp-config.php` as `NIA_DASHSCOPE_API_KEY` / `NIA_DEEPGRAM_API_KEY`.
3. **Brain.** NIA's prompt is stored in WordPress (option `nia_brain`, editable on the settings page). It was imported from `brain/`; after editing the Markdown here, paste the combined text there (persona, call flow, guardrails, then knowledge).
4. **Try it while switched off:** as an admin, open any page with `?nia_preview=1`. Then tick Enabled.

## Set up (separate Node server, optional)
1. Same key as above.
2. **Run the server** (needs HTTPS and a public URL, e.g. a small VPS, Alibaba ECS or Docker):
   ```
   cd server && cp .env.example .env   # fill DASHSCOPE_API_KEY and WP_LEAD_TOKEN
   node --env-file=.env src/index.js
   ```
   Docker: build from the repo root with `docker build -f server/Dockerfile -t nia .`
   Check `GET /health` shows `keySet: true`.
3. **WordPress.** Settings > NIA Voice: choose "On a separate NIA server", copy the lead token into `WP_LEAD_TOKEN`, enter the server URL, tick Enabled, Save.

## Notes and limits
- Voice and text go to Alibaba Cloud for processing; the widget says so. Leads are saved only after the visitor says yes.
- Pricing and offers are intentionally not in the knowledge; NIA hands those to the team.
- **US region:** Alibaba documents no OpenAI-compatible mode for speech recognition in the US region, so the server uses the native DashScope API for it. Qwen TTS is documented only for Singapore, Beijing and Frankfurt, so voice output defaults to the visitor's browser voice (`TTS_PROVIDER=none`). For a better voice set `TTS_PROVIDER=deepgram` and `DEEPGRAM_API_KEY`, or `dashscope` if your US console lists a TTS model. Confirm model names in your US console.
- Speech-to-text accepts the browser's recording format (webm/mp4). If recognition fails on a browser, check `ASR_MODEL` and the audio format in the Model Studio docs. This build was tested against mocks; run a real call before launch.
- Lead emails go to the WordPress admin email; change with the `nia_lead_recipient` filter.
- Sessions live in server memory and expire after 30 minutes. Rate limits apply per IP.
