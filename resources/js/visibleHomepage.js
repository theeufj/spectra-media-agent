import { observeVisibility } from '@/utils/landingVisibility';

// This entry runs once the server-rendered homepage is parsed. It must stay
// independent of React and of the larger interactive preview bundle.
if (document.querySelector('#app main')) observeVisibility('landing_visible');
