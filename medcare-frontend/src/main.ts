// Third-party CSS first, our stylesheets last so they can override it
import '@fontsource-variable/hanken-grotesk';
import './app.css';
import './dashboard/dashboard.css';

import { mount } from 'svelte';
import App from './App.svelte';

const target = document.getElementById('app');
if (!target) throw new Error('Missing <div id="app"> in index.html');

export default mount(App, { target });
