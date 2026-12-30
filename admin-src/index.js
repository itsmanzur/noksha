import { createRoot, render } from '@wordpress/element';
import { App } from './App';
import { keepAdminMenuPinned } from './adminMenuPin';
import './styles/tokens.css';
import './styles/shell.css';
import './styles/screens.css';
import './ui';
import './style.css';
import './styles/look.css';

const root = document.getElementById('bepari-root');
if (root) {
  const app = <App />;
  if (typeof createRoot === 'function') {
    createRoot(root).render(app);
  } else {
    render(app, root);
  }
  keepAdminMenuPinned(root);
}
