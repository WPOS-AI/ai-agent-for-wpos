import type { Agent } from '../types';
import { t as translate } from '../i18n';
import { MCP_SERVER_ACF, MCP_SERVER_EWB, MCP_SERVER_WP } from './legacyProtocol';

export const AGENT_LIST: Agent[] = [
  {
    id: 'general',
    name: 'General',
    description: 'Default agent with full capabilities',
    icon: 'bot',
  },
  {
    id: 'orchestrator',
    name: 'Orchestrator',
    description: 'Task coordinator for complex workflows',
    icon: 'workflow',
  },
  {
    id: MCP_SERVER_EWB,
    name: 'Widget Designer',
    description: 'Elementor widget design specialist',
    icon: 'palette',
  },
  {
    id: MCP_SERVER_WP,
    name: 'Content Manager',
    description: 'WordPress content management',
    icon: 'file-text',
  },
  {
    id: MCP_SERVER_ACF,
    name: 'ACF Specialist',
    description: 'Advanced Custom Fields operations',
    icon: 'database',
  },
  {
    id: 'builder-bridge',
    name: 'Builder Bridge',
    description: 'Page builder integration',
    icon: 'blocks',
  },
];

export function getAgentById(id: string): Agent | undefined {
  return AGENT_LIST.find((a) => a.id === id);
}

export function getDefaultAgent(): Agent {
  return AGENT_LIST[0];
}

/* Catalog keys for the built-in agents' visible labels. The `name` and
   `description` above stay English: they are what the rest of the app and the
   bug report carry. Only the text on screen is translated, and only while the
   agent still carries the built-in English text, so a name the server sends
   for the same id is shown as it came. */
const AGENT_LABEL_KEYS: Record<string, string> = {
  general: 'composer.agents.general',
  orchestrator: 'composer.agents.orchestrator',
  [MCP_SERVER_EWB]: 'composer.agents.widgetDesigner',
  [MCP_SERVER_WP]: 'composer.agents.contentManager',
  [MCP_SERVER_ACF]: 'composer.agents.acfSpecialist',
  'builder-bridge': 'composer.agents.builderBridge',
};

/** The agent's name as shown in the UI, in the current language. */
export function agentDisplayName(agent: Pick<Agent, 'id' | 'name'>): string {
  const key = AGENT_LABEL_KEYS[agent.id];
  if (!key || getAgentById(agent.id)?.name !== agent.name) return agent.name;
  return translate(`${key}.name`);
}

/** The agent's one-line description as shown in the UI, in the current language. */
export function agentDisplayDescription(agent: Pick<Agent, 'id' | 'description'>): string {
  const key = AGENT_LABEL_KEYS[agent.id];
  if (!key || getAgentById(agent.id)?.description !== agent.description) return agent.description;
  return translate(`${key}.description`);
}
