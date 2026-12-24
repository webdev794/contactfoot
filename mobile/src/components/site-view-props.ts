// Props of SiteView (site-view.tsx on phones, site-view.web.tsx in the browser): a website page shown inside the app.

export interface SiteViewProps {
  /** The website path to open ("/opportunities"); the app's language is added (?lang=). */
  path: string;
  /** Change it to open `path` again (a tap on the page already open). */
  nonce?: number;
  /** Called with the website path after each page change ("/messages/4"). */
  onPathChange?: (path: string) => void;
  /** The website went to its Home (after sign-in, sign-out, or its logo): the app shows its own Home instead. */
  onSiteHome: () => void;
  /** JavaScript run in each page once it is loaded (phones only; the sign-out screen). */
  injectOnLoad?: string;
  /** Covers the page with a waiting panel saying this text (the sign-out screen). */
  coverText?: string;
}
