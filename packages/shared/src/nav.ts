// Website pages and menu, defined once for the web app (and later the Expo app).
//
// - `path` is the English URL slug. The Laravel routes are generated from this list:
//   backend/vite.config.js writes backend/routes/pages.json on every `npm run dev` / `npm run build`,
//   and backend/routes/web.php registers a route for each entry.
// - `built: false` -> the page renders the branded "Coming soon" page with its translated title.
//   When a page is built, set `built: true` and add its own route in backend/routes/web.php.
// - Labels are translation keys: menu label `nav.<id>`, page header `pages.<id>.title|subtitle`,
//   "All services" card subtitle `services.<id>`.

export type PageId =
    | 'home'
    | 'opportunities'
    | 'passport'
    | 'career'
    | 'video_studio'
    | 'virtual_trials'
    | 'training'
    | 'scholarships'
    | 'messages'
    | 'protect'
    | 'admin'
    | 'agents'
    | 'coaches'
    | 'clubs'
    | 'photographers'
    | 'community'
    | 'sponsors'
    | 'news'
    | 'trial_days'
    | 'womens_football'
    | 'value'
    | 'compare_players'
    | 'free_agents'
    | 'compare_offers'
    | 'training_rewards'
    | 'plans';

export interface Page {
    id: PageId;
    path: string;
    built: boolean;
    /** Only users with role "admin" see the link and can open the page. */
    adminOnly?: boolean;
}

export const PAGES: readonly Page[] = [
    { id: 'home', path: '/', built: true },
    { id: 'opportunities', path: '/opportunities', built: true },
    { id: 'passport', path: '/passport', built: false },
    { id: 'career', path: '/career', built: false },
    { id: 'video_studio', path: '/video-studio', built: false },
    { id: 'virtual_trials', path: '/virtual-trials', built: false },
    { id: 'training', path: '/training', built: false },
    { id: 'scholarships', path: '/scholarships', built: false },
    { id: 'messages', path: '/messages', built: false },
    { id: 'protect', path: '/protect', built: false },
    { id: 'admin', path: '/admin', built: false, adminOnly: true },
    { id: 'agents', path: '/agents', built: false },
    { id: 'coaches', path: '/coaches', built: false },
    { id: 'clubs', path: '/clubs', built: false },
    { id: 'photographers', path: '/photographers', built: false },
    { id: 'community', path: '/community', built: false },
    { id: 'sponsors', path: '/sponsors', built: false },
    { id: 'news', path: '/news', built: false },
    { id: 'trial_days', path: '/trial-days', built: false },
    { id: 'womens_football', path: '/womens-football', built: false },
    { id: 'value', path: '/value', built: false },
    { id: 'compare_players', path: '/compare-players', built: false },
    { id: 'free_agents', path: '/free-agents', built: false },
    { id: 'compare_offers', path: '/compare-offers', built: false },
    { id: 'training_rewards', path: '/training-rewards', built: false },
    { id: 'plans', path: '/plans', built: false },
];

export const pageById = (id: PageId): Page => {
    const page = PAGES.find((p) => p.id === id);
    if (!page) throw new Error(`Unknown page ${id}`);
    return page;
};

export type MenuGroupId = 'my_space' | 'network' | 'football' | 'data';

export type MenuEntry = { type: 'link'; page: PageId } | { type: 'group'; id: MenuGroupId; pages: PageId[] };

/** Header menu, in order (labels: nav.<page id> / nav.<group id>). */
export const MENU: readonly MenuEntry[] = [
    { type: 'link', page: 'home' },
    { type: 'link', page: 'opportunities' },
    {
        type: 'group',
        id: 'my_space',
        pages: ['passport', 'career', 'video_studio', 'virtual_trials', 'training', 'scholarships', 'messages', 'protect', 'admin'],
    },
    { type: 'group', id: 'network', pages: ['agents', 'coaches', 'clubs', 'photographers', 'community', 'sponsors'] },
    { type: 'group', id: 'football', pages: ['news', 'trial_days', 'womens_football'] },
    { type: 'group', id: 'data', pages: ['value', 'compare_players', 'free_agents', 'compare_offers', 'training_rewards'] },
    { type: 'link', page: 'plans' },
];

/** Home page "All services" grid, in the prototype's order (24 cards). */
export const SERVICES: readonly PageId[] = [
    'opportunities',
    'passport',
    'career',
    'value',
    'compare_players',
    'free_agents',
    'compare_offers',
    'training_rewards',
    'video_studio',
    'virtual_trials',
    'training',
    'scholarships',
    'messages',
    'agents',
    'coaches',
    'clubs',
    'photographers',
    'community',
    'sponsors',
    'news',
    'trial_days',
    'womens_football',
    'protect',
    'plans',
];
