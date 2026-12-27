<x-mcp::app title="SiteToSpend Creative Studio">
    <x-slot:head>
        <style>
            :root {
                color-scheme: light;
                --ink: #111a29; --muted: #526175; --line: #dedfdf; --paper: #fff; --stone: #f7f7f5;
                --accent: #ac3700; --tint: #fff2e8; --error: #a22620;
            }
            :root[data-theme="dark"] {
                --ink: #f1f4f9; --muted: #b9c2d2; --line: #434851; --paper: #171b22; --stone: #252a32;
                --accent: #ffad80; --tint: #442b20; --error: #ffa79e;
            }
            * { box-sizing: border-box; }
            [hidden] { display: none !important; }
            body { margin: 0; font: 14px/1.45 var(--font-sans, system-ui, sans-serif); background: var(--paper); color: var(--ink); }
            main { max-width: 900px; margin: auto; padding: 15px; overflow-wrap: anywhere; }
            p, h1, h2 { margin: 0; }
            h1 { font-size: 19px; letter-spacing: -.5px; }
            h2 { font-size: 16px; }
            small, .muted { color: var(--muted); font-size: 13px; }
            .row, .fields { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
            .row { justify-content: space-between; }
            .stack { display: grid; gap: 12px; grid-template-columns: minmax(0, 1fr); }
            header { border-bottom: 1px solid var(--line); padding-bottom: 12px; }
            #composer { margin: 12px 0 0; padding: 0; border: 0; min-width: 0; }
            footer { border-top: 1px solid var(--line); padding-top: 8px; margin-top: 12px; }
            button, input, textarea, select { color: inherit; background: var(--paper); font: inherit; border: 1px solid var(--line); border-radius: 9px; padding: 8px 11px; min-width: 0; max-width: 100%; }
            button { font-weight: 600; cursor: pointer; }
            button:hover { border-color: var(--accent); }
            button:disabled { cursor: default; opacity: .55; }
            .main { background: #b43800; border-color: #b43800; color: white; }
            .link { background: transparent; color: var(--accent); border: none; padding: 5px 0; font-size: 13px; }
            .link:hover { text-decoration: underline; }
            :focus-visible { outline: 3px solid #4287db; outline-offset: 2px; }
            #assets { display: grid; gap: 10px; grid-template-columns: repeat(auto-fit, minmax(min(125px, 100%), 1fr)); }
            .draft { padding: 0; display: flex; flex-direction: column; text-align: left; overflow: hidden; }
            .draft[aria-pressed="true"] { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--tint); }
            .image { display: grid; place-items: center; width: 100%; aspect-ratio: 1; max-height: 265px; background: var(--stone); color: var(--muted); }
            .image img { display: block; object-fit: contain; width: 100%; height: 100%; min-height: 0; }
            #assets.enlarged .draft[aria-pressed="false"] { display: none; }
            #assets.enlarged .draft[aria-pressed="true"] { display: flex; }
            #assets.enlarged .image { max-height: 420px; }
            .title { padding: 8px 10px 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; width: 100%; }
            .draft small { padding: 0 10px 8px; font-weight: 400; }
            #notice:not(:empty), .feedback p { padding: 10px; border-radius: 9px; background: var(--stone); }
            #notice:not(:empty) { margin-top: 10px; }
            #notice.error { color: var(--error); }
            .feedback p { border-left: 3px solid var(--accent); }
            .feedback, #caption { white-space: pre-wrap; }
            label { font-weight: 600; }
            input:not([type=checkbox]), textarea { width: 100%; display: block; margin-top: 4px; font-weight: 400; resize: vertical; }
            select { margin-left: 3px; font-weight: 400; }
            #address { width: 100%; margin-top: 8px; }
            @media (max-width: 440px) {
                main { padding: 10px; }
                #assets { grid-template-columns: 1fr; }
                .draft { display: grid; grid-template-columns: 82px minmax(0, 1fr); grid-template-rows: auto auto; }
                .image { grid-row: span 2; }
                .title { align-self: end; }
                .draft small { align-self: start; }
                input, select, textarea { font-size: 16px; }
            }
        </style>
    </x-slot:head>

    <main id="creative-studio" data-portal="{{ config('app.url') }}">
        <header class="row">
            <div class="fields">
                <svg width="24" height="24" viewBox="0 0 40 40" fill="none" stroke="#ff5500" stroke-width="5.7" aria-hidden="true">
                    <path d="M20 0v40M0 20h40M6 6l28 28M6 34 34 6"/>
                </svg>
                <div><h1>Creative Studio</h1><p id="business" class="muted"></p></div>
            </div>
            <button id="new" class="main" hidden>New draft</button>
        </header>
        <p id="notice" role="status" aria-live="polite">Waiting for Creative Studio…</p>
        <input id="address" aria-label="Copy this SiteToSpend link" readonly hidden>
        <section id="workspace" hidden>
            <div id="gallery" class="stack">
                <div class="row">
                    <p id="quota" class="muted"></p>
                    <div class="fields">
                        <button class="link" id="latest">Latest</button>
                        <button class="link" id="older">Older</button>
                        <button class="link" id="refresh">Refresh</button>
                    </div>
                </div>
                <p id="empty">No images yet. Create your first private draft or open the studio to upload a reference.</p>
                <div id="assets" aria-label="Creative drafts"></div>
                <div class="stack" id="selection" hidden>
                    <div class="row">
                        <h2 id="selected-title"></h2>
                        <button class="link" id="zoom" aria-expanded="false" aria-controls="assets">Enlarge preview</button>
                    </div>
                    <p id="caption"></p>
                    <div id="feedback" class="feedback stack"></div>
                    <div class="fields">
                        <button id="edit">Create revision</button>
                        <button id="review" class="main">Share for review</button>
                    </div>
                    <small id="review-help">Choose reviewers and confirm in SiteToSpend. No publishing access is granted.</small>
                </div>
            </div>
            <fieldset id="composer" class="stack" aria-labelledby="mode" hidden>
                <h2 id="mode"></h2>
                <div id="revision-feedback" class="feedback stack" hidden></div>
                <label><span id="prompt-label">Image prompt</span>
                    <textarea name="prompt" rows="3" required minlength="5" maxlength="2500"></textarea>
                </label>
                <label>Title (optional)<input name="title" maxlength="100"></label>
                <label>Caption for review (optional)<textarea name="caption" rows="2" maxlength="2200"></textarea></label>
                <div class="fields">
                    <label>Format <select name="format" required></select></label>
                    <label>Versions <select name="count"><option>1</option><option>2</option><option>3</option></select></label>
                    <label id="logo"><input name="logo" type="checkbox"> Use brand logo</label>
                </div>
                <small id="cost" aria-live="polite"></small>
                <div class="fields">
                    <button type="button" id="generate" class="main">Generate</button>
                    <button type="button" id="cancel">Cancel</button>
                </div>
            </fieldset>
            <footer class="row">
                <button class="link" id="portal">Open full studio</button>
                <button class="link" id="inbox">Creative Review inbox</button>
            </footer>
        </section>
        <template id="card">
            <button class="draft" type="button">
                <span class="image"></span>
                <span class="title"></span>
                <small></small>
            </button>
        </template>
    </main>
    <script type="module">
        {!! file_get_contents(resource_path('js/mcp/creative-studio.js')) !!}
        window.createMcpApp(app => mountCreativeStudio(app, document.getElementById('creative-studio')));
    </script>
</x-mcp::app>
