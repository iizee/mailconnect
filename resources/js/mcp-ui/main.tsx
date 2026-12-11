import { createRoot } from 'react-dom/client';
import { AdminSettings } from './admin-settings';
import { EmailConfirmation } from './email-confirmation';
import { connectHost, connectPreview, type CallTool } from './connection';

const container = document.getElementById('mcp-ui');

if (container) {
    const root = createRoot(container);
    const { previewTool, csrfToken } = container.dataset;

    if (container.hasAttribute('data-email-confirmation')) {
        root.render(<EmailConfirmation />);
    } else if (previewTool && csrfToken) {
        const theme = window.matchMedia('(prefers-color-scheme: dark)');
        const applyTheme = () => {
            document.documentElement.dataset.theme = theme.matches ? 'dark' : 'light';
        };
        theme.addEventListener('change', applyTheme);
        applyTheme();
        root.render(<AdminSettings call={connectPreview(previewTool, csrfToken)} />);
    } else {
        let call: CallTool | undefined;
        let displayName: string | undefined;
        const render = () => root.render(<AdminSettings call={call} openingName={displayName} />);
        render();
        void connectHost((connected) => {
            call = connected;
            render();
        }, (name) => {
            displayName = name;
            render();
        }).catch(() => root.render(<AdminSettings connectionFailed />));
    }
}
