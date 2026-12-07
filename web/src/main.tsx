import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import '@fontsource-variable/outfit';
import '@fontsource-variable/sora';
import { AuthProvider } from './auth/AuthProvider';
import { ReauthProvider } from './auth/ReauthProvider';
import { App } from './App';
import { registerPwa } from './pwa/registerPwa';
import './i18n';
import './index.css';
import './skin.css';
import './skin-v2.css';
import './ui-polish.css';
import './demo-polish.css';
import { bootAutoTranslate } from './i18n/autoTranslate';

document.documentElement.classList.add('crm-v2');

const root = document.getElementById('root');
if (!root) throw new Error('Brak #root');

registerPwa();

createRoot(root).render(
  <StrictMode>
    <BrowserRouter>
      <AuthProvider>
        <ReauthProvider>
          <App />
        </ReauthProvider>
      </AuthProvider>
    </BrowserRouter>
  </StrictMode>
);

bootAutoTranslate();
