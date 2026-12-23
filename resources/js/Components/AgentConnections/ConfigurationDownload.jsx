import { useId, useState } from 'react';
import { ArrowDownTrayIcon } from '@heroicons/react/24/outline';
import { BUTTON } from '@/Components/CreativeStudio/StudioControls';

function configuration(endpoint, editor, tokenMode) {
    const server = { type: 'http', url: endpoint };
    if (tokenMode) {
        server.headers = {
            Authorization: editor ? 'Bearer ${input:sitetospend-token}' : 'Bearer ${SITETOSPEND_MCP_TOKEN}',
        };
    }
    if (!editor) return { mcpServers: { sitetospend: server } };

    const config = { servers: { sitetospend: server } };
    if (tokenMode) {
        config.inputs = [{
            id: 'sitetospend-token', type: 'promptString', password: true,
            description: 'SiteToSpend personal access token',
        }];
    }
    return config;
}

// The download contains only the server address and references to client-managed secrets.
export default function ConfigurationDownload({ endpoint, format, mode }) {
    const hintId = useId();
    const vscode = format === 'vscode';
    const [layout, setLayout] = useState('copilot');
    const editor = vscode && layout === 'editor';
    const filename = editor ? 'mcp.json' : vscode ? 'mcp-config.json' : 'sitetospend-mcp.json';
    const tokenMode = mode === 'token';
    const json = JSON.stringify(configuration(endpoint, editor, tokenMode), null, 2);

    return <div className="min-w-0 space-y-2">
        {vscode && <label className="block font-semibold">Configuration format
            <select value={layout} onChange={event => setLayout(event.target.value)}
                className="mt-1 block h-11 w-full rounded-lg border-stone-300 text-sm font-normal">
                <option value="copilot">Copilot · mcp-config.json</option>
                <option value="editor">Editor-managed · mcp.json</option>
            </select>
        </label>}
        <a className={BUTTON} href={'data:application/json;charset=utf-8,' + encodeURIComponent(json)}
            download={filename} aria-describedby={hintId}>
            <ArrowDownTrayIcon aria-hidden="true" className="h-4 w-4" />Download JSON
        </a>
        <div id={hintId} className="space-y-1 break-words text-sm leading-6 text-slate-600">
            {vscode ? <p>Merge the SiteToSpend entry into your {editor ? 'editor' : 'Copilot'} configuration in <code>{filename}</code>. Keep any other servers.</p>
                : <p>Formats vary. Use this template if your app supports <code>mcpServers</code> and Streamable HTTP.</p>}
            {tokenMode && (editor
                ? <p>VS Code will prompt for your token when the server starts.</p>
                : <p>Set <code className="break-all">SITETOSPEND_MCP_TOKEN</code> in your app’s environment. It must support environment variables in custom headers.</p>)}
        </div>
    </div>;
}
