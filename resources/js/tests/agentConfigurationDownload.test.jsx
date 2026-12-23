import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import ConfigurationDownload from '@/Components/AgentConnections/ConfigurationDownload';

afterEach(cleanup);

const endpoint = 'https://portal.example.org/mcp';
const server = { type: 'http', url: endpoint };

function download(filename) {
    const link = screen.getByRole('link', { name: 'Download JSON' });
    expect(link).toHaveAttribute('download', filename);
    expect(link.href).toMatch(/^data:application\/json;charset=utf-8,/);
    return JSON.parse(decodeURIComponent(link.href.split(',')[1]));
}

describe('MCP configuration downloads', () => {
    it('offers a secret-free OAuth file in each format', () => {
        const { rerender } = render(<ConfigurationDownload endpoint={endpoint} format="vscode" mode="oauth" />);
        expect(download('mcp-config.json')).toEqual({ mcpServers: { sitetospend: server } });
        fireEvent.change(screen.getByLabelText('Configuration format'), { target: { value: 'editor' } });
        expect(download('mcp.json')).toEqual({ servers: { sitetospend: server } });
        rerender(<ConfigurationDownload endpoint={endpoint} format="generic" mode="oauth" />);
        expect(download('sitetospend-mcp.json')).toEqual({ mcpServers: { sitetospend: server } });
        expect(screen.getByRole('link')).toHaveAccessibleDescription(/Formats vary.*Streamable HTTP/);
    });

    it('prompts for a masked token in VS Code and references the same input in the header', () => {
        render(<ConfigurationDownload endpoint={endpoint} format="vscode" mode="token" />);
        expect(download('mcp-config.json').mcpServers.sitetospend.headers.Authorization).toBe('Bearer ${SITETOSPEND_MCP_TOKEN}');
        fireEvent.change(screen.getByLabelText('Configuration format'), { target: { value: 'editor' } });
        const config = download('mcp.json');
        expect(config.inputs).toEqual([{
            id: 'sitetospend-token', type: 'promptString', password: true, description: expect.any(String),
        }]);
        expect(config.servers.sitetospend).toEqual({
            ...server, headers: { Authorization: 'Bearer ${input:sitetospend-token}' },
        });
    });

    it('uses a portable environment reference and drops the header on switching to OAuth', () => {
        const { rerender } = render(<ConfigurationDownload endpoint={endpoint} format="generic" mode="token" />);
        expect(download('sitetospend-mcp.json')).toEqual({
            mcpServers: { sitetospend: { ...server, headers: { Authorization: 'Bearer ${SITETOSPEND_MCP_TOKEN}' } } },
        });
        expect(screen.getByRole('link')).toHaveAccessibleDescription(/SITETOSPEND_MCP_TOKEN.*custom headers/);
        rerender(<ConfigurationDownload endpoint={endpoint} format="generic" mode="oauth" />);
        expect(download('sitetospend-mcp.json').mcpServers.sitetospend).not.toHaveProperty('headers');
    });
});
