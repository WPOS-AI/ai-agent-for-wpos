// Playbook types — mirror the JSON shape served by GET /api/playbook.
// The backend returns raw memory; the panel owns presentation (labels/colors).

export type PlaybookSource = 'user' | 'agent' | 'inherited';
export type PlaybookKind = 'constraint' | 'default' | 'observation';
export type PlaybookConf = 'high' | 'med' | 'low';
export type PlaybookStatus = 'active' | 'superseded' | 'archived';
export type PlaybookState = 'active' | 'new' | 'import';

export interface PlaybookEntry {
  id: string;
  ch?: string;
  text: string;
  source: PlaybookSource;
  ref?: string | null;
  conf: PlaybookConf;
  kind: PlaybookKind;
  scope?: string[];
  ts?: string | null;
  status: PlaybookStatus;
  supersedes?: string;
  /** Set on an exception the owner allowed: the id of the rule it narrows. */
  exceptionTo?: string;
  pinned?: boolean;
  pinWhy?: string;
  provisional?: boolean;
  suggestKind?: PlaybookKind;
}

export interface PlaybookChapter {
  id: string;
  name: string;
  blurb: string;
}

export interface PlaybookBranch {
  id: string;
  name: string;
  blurb?: string;
  opened?: string | null;
  entries: PlaybookEntry[];
}

export interface PlaybookJournalEntry {
  text: string;
  ts?: string | null;
  ref?: string | null;
}

export interface PlaybookInboxAdd {
  id: string;
  type?: 'add';
  ch?: string;
  /** The question shown to the owner. */
  text: string;
  /** The plain statement saved if they accept it. */
  fact?: string;
  /** Id of the entry this replaces; accepting retires it (kept in history). */
  replaces?: string;
  source: PlaybookSource;
  conf?: PlaybookConf;
  kind?: PlaybookKind;
  target: string;
}

export interface PlaybookInboxChallenge {
  id: string;
  type: 'challenge';
  targetId: string;
  text: string;
  /** The narrower entry saved if the owner allows an exception. */
  exception?: string;
  scope?: string[];
  source: PlaybookSource;
}

export type PlaybookInboxItem = PlaybookInboxAdd | PlaybookInboxChallenge;

export interface PlaybookRecent {
  id: string;
  ch?: string;
  text: string;
  source: PlaybookSource;
  ts?: string;
}

export interface PlaybookLastChange {
  title: string;
  when?: string;
  used: string[];
}

export interface PlaybookData {
  site: string;
  identity: string;
  owner: string;
  state: PlaybookState;
  chapters: PlaybookChapter[];
  entries: PlaybookEntry[];
  branches: PlaybookBranch[];
  journal: PlaybookJournalEntry[];
  inbox: PlaybookInboxItem[];
  recentlyLearned: PlaybookRecent[];
  lastChange: PlaybookLastChange | null;
  import?: { scanned: string; found: number };
}
