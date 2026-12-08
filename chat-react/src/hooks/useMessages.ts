import * as React from 'react';
import type {
  Message,
  ToolUse,
  SubagentLogEntry,
  MessageStats,
  StreamEventMessage,
  ToolUseMessage,
  ToolResultMessage,
  ResultMessage,
  UploadedFile,
  TodoItem,
} from '../types';
import { generatePrefixedId } from '../utils/id';
import { formatToolDisplayName } from '../utils/toolDisplayName';
import { extractResultImages } from '../utils/toolResultImages';

interface UseMessagesOptions {
  initialMessages?: Message[];
}

// H4: how long after the previous assistant bubble a new message_start is still
// considered a continuation of that same turn (and appended) rather than a new
// bubble. Pure wall-clock heuristic — there is no backend continuation signal.
// Measured against the LAST STREAM ACTIVITY (the previous round's stop / tool
// result), not the bubble's creation time: a turn with several tool calls runs
// far longer than 10 s, and measuring from creation made it alternate between
// "continue" and "new bubble" every other round (27 Aug 2026 streaming
// investigation, finding 5).
const CONTINUATION_WINDOW_MS = 10000;

interface UseMessagesReturn {
  messages: Message[];
  messagesRef: React.MutableRefObject<Message[]>;
  isStreaming: boolean;
  isThinking: boolean;
  thinkingDuration: number;
  addUserMessage: (content: string, files?: UploadedFile[], extra?: Pick<Message, 'steerState' | 'conversationRefs'>) => Message;
  handleStreamEvent: (event: StreamEventMessage) => void;
  handleToolUse: (tool: ToolUseMessage) => void;
  handleToolResult: (result: ToolResultMessage) => void;
  handleResult: (result: ResultMessage) => void;
  pushSubagentLog: (parentToolUseId: string, log: SubagentLogEntry) => void;
  setError: (messageId: string, error: string) => void;
  clearMessages: () => void;
  clearStreamingState: () => void;
  setMessages: React.Dispatch<React.SetStateAction<Message[]>>;
}

export function useMessages(options: UseMessagesOptions = {}): UseMessagesReturn {
  const { initialMessages = [] } = options;

  const [messages, setMessages] = React.useState<Message[]>(initialMessages);
  // Ref to current messages — accessible from callbacks without stale closures
  const messagesRef = React.useRef(messages);
  messagesRef.current = messages;

  const [isStreaming, setIsStreaming] = React.useState(false);
  const [isThinking, setIsThinking] = React.useState(false);
  const [thinkingDuration, setThinkingDuration] = React.useState(0);

  // Refs for optimized streaming
  const streamBufferRef = React.useRef<string>('');
  const thinkingBufferRef = React.useRef<string>('');
  const currentMessageIdRef = React.useRef<string | null>(null);
  const currentToolIdRef = React.useRef<string | null>(null);
  const currentToolNameRef = React.useRef<string | null>(null);
  const toolInputBufferRef = React.useRef<string>('');
  // H1: text/thinking deltas and tool input_json deltas each get their OWN RAF
  // handle. They used to share one `rafIdRef`, so a tool-input flush would
  // cancelAnimationFrame() the pending text flush (and vice-versa) — dropping
  // streaming updates whenever text and tool deltas interleaved within a frame.
  const textRafIdRef = React.useRef<number | null>(null);
  const toolRafIdRef = React.useRef<number | null>(null);
  const currentModelRef = React.useRef<string | null>(null);
  const messageStartTimeRef = React.useRef<number | null>(null);
  const pendingToolsRef = React.useRef<Map<string, ToolUse>>(new Map());
  const pendingToolResultsRef = React.useRef<Map<string, { result: string; isError: boolean; images?: string[]; partial?: boolean }>>(new Map());
  const isThinkingRef = React.useRef(false);
  const thinkingStartRef = React.useRef<number | null>(null);
  const thinkingDurationRef = React.useRef(0);
  // True once a tool_use block has started since the last text block began.
  // Gates the #135 "each narration step is its own paragraph" split so it only
  // fires when a tool actually sits BETWEEN two text blocks. CONSECUTIVE text
  // blocks (the backend re-chunking one paragraph, sometimes mid-word) keep
  // appending to the same message instead of fragmenting it — e.g. "Re" +
  // "opened" stays "Reopened" rather than splitting into two bubbles.
  const sawToolSinceTextRef = React.useRef(false);
  // Wall clock of the last stream event for the bubble being written (start,
  // delta, block stop, message stop). The continuation rule in message_start
  // reads this so a multi-round tool turn stays ONE bubble.
  const lastStreamActivityRef = React.useRef(0);
  // The bubble this hook last streamed into and its full text/thinking as of
  // the latest message_start / message_stop. Lets message_start seed a
  // continuation from state that is not rendered yet (see planMessageStart).
  const lastBubbleRef = React.useRef<{ id: string; text: string; thinking: string } | null>(null);

  /** `extra` carries the few flags a caller needs stamped ON the message as it
   *  is created rather than patched in afterwards — currently only
   *  `steerState`, where a second render would flash the bubble through its
   *  plain state before the "Queued" pill appeared. */
  const addUserMessage = React.useCallback((
    content: string,
    files?: UploadedFile[],
    extra?: Pick<Message, 'steerState' | 'conversationRefs'>,
  ): Message => {
    const message: Message = {
      id: generatePrefixedId('user'),
      role: 'user',
      content,
      timestamp: Date.now(),
      files: files && files.length > 0 ? files : undefined,
      ...extra,
    };
    // A user bubble now follows the last streamed one, so it can no longer be
    // "the last message" for message_start's continuation plan.
    lastBubbleRef.current = null;
    setMessages((prev) => [...prev, message]);
    return message;
  }, []);

  const updateStreamingContent = React.useCallback(() => {
    // H1: uses textRafIdRef only — must not clobber the tool-input flush.
    if (textRafIdRef.current) {
      cancelAnimationFrame(textRafIdRef.current);
    }

    textRafIdRef.current = requestAnimationFrame(() => {
      const messageId = currentMessageIdRef.current;
      const textContent = streamBufferRef.current;
      const thinkingContent = thinkingBufferRef.current;
      setMessages((prev) => {
        // A mid-turn user message can sit after this assistant. Codex steering
        // continues the same stream without sending another message_start.
        const lastIdx = prev.findIndex(m => m.id === messageId);
        if (lastIdx < 0) return prev;

        const last = prev[lastIdx];
        if (!last.isStreaming) return prev;

        const updates: Partial<Message> = {};
        if (textContent !== last.content) {
          updates.content = textContent;
        }

        if (thinkingContent && thinkingContent !== last.thinking?.[0]?.content) {
          updates.thinking = [{
            id: `thinking-${last.id}`,
            content: thinkingContent,
          }];
        }

        if (Object.keys(updates).length === 0) return prev;

        return [
          ...prev.slice(0, lastIdx),
          { ...last, ...updates },
          ...prev.slice(lastIdx + 1),
        ];
      });
    });
  }, []);

  /**
   * Which bubble a message_start writes into, decided from what is KNOWN now
   * (the last rendered messages + the bubble this hook last streamed), not from
   * a deferred setMessages updater. See the message_start case.
   *
   * `lastBubbleRef` covers the gap between a stream event and the render that
   * shows it: in one WebSocket burst the previous round's bubble (and its final
   * text) may not be rendered yet, so messagesRef alone would miss it.
   */
  const planMessageStart = React.useCallback((incomingId: string, sinceLastActivity: number): {
    kind: 'existing' | 'continue' | 'new';
    id: string;
    text: string;
    thinking: string;
    steer?: boolean;
  } => {
    const rendered = messagesRef.current;
    const lb = lastBubbleRef.current;
    const lbUnrendered = !!lb && !rendered.some((m) => m.id === lb.id);
    const known = (id: string) => {
      if (lb && lb.id === id) {
        // Still open (no message_stop yet): the live buffers are newest.
        if (currentMessageIdRef.current === id) {
          return { text: streamBufferRef.current, thinking: thinkingBufferRef.current || lb.thinking };
        }
        return { text: lb.text, thinking: lb.thinking };
      }
      const m = rendered.find((r) => r.id === id);
      return m ? { text: m.content || '', thinking: m.thinking?.[0]?.content || '' } : null;
    };
    const withSeparator = (text: string) => (text && !text.endsWith('\n\n') ? `${text}\n\n` : text);

    const existing = known(incomingId);
    if (existing) return { kind: 'existing', id: incomingId, ...existing };

    // H4: continuation heuristic. The backend gives us no explicit "this
    // message_start continues the previous turn" signal or shared message-id,
    // so we fall back to a wall-clock window: if the last bubble is an
    // assistant reply whose stream was active less than CONTINUATION_WINDOW_MS
    // ago (the previous round's message_stop and the tool result sit right
    // before this message_start), treat this new stream as a continuation of
    // it (append) rather than a fresh bubble. A user message in between (a new
    // turn or a steer) makes `last` a user bubble, so a new assistant bubble
    // opens. Replace with a backend continuation flag if one ever lands.
    const last = lbUnrendered ? { id: lb!.id, role: 'assistant' as const } : rendered[rendered.length - 1];
    if (last && last.role === 'assistant' && sinceLastActivity < CONTINUATION_WINDOW_MS) {
      const seed = known(last.id) || { text: '', thinking: '' };
      // Paragraph separator so sentences across rounds don't run together
      // (e.g. "...tool.Now let me...").
      return { kind: 'continue', id: last.id, text: withSeparator(seed.text), thinking: seed.thinking };
    }

    /* A steer renders the user's correction as its own bubble the instant it's
       sent (steerRun), ahead of the agent's reply to it — so by the time THIS
       message_start lands, the assistant bubble it's continuing is no longer
       `last`, it's one further back, with the steer message sandwiched after
       it. Recognize that specific shape and keep treating it as ONE continuous
       answer, not a fresh bubble (#1290 B). `steerState` (set only by
       steerRun, never by a fresh prompt) is what tells the two apart. */
    const prevLast = lbUnrendered ? undefined : rendered[rendered.length - 2];
    const lastMsg = lbUnrendered ? undefined : rendered[rendered.length - 1];
    if (
      lastMsg && lastMsg.role === 'user' &&
      (lastMsg.steerState === 'queued' || lastMsg.steerState === 'delivered') &&
      prevLast?.role === 'assistant' &&
      Date.now() - prevLast.timestamp < CONTINUATION_WINDOW_MS
    ) {
      const seed = known(prevLast.id) || { text: '', thinking: '' };
      return { kind: 'continue', id: prevLast.id, text: withSeparator(seed.text), thinking: seed.thinking, steer: true };
    }

    return { kind: 'new', id: incomingId, text: '', thinking: '' };
  }, []);

  const handleStreamEvent = React.useCallback((msg: StreamEventMessage) => {
    const { event } = msg;
    // Read BEFORE stamping: message_start needs the gap since the previous
    // round's last event, not zero.
    const sinceLastActivity = Date.now() - lastStreamActivityRef.current;
    lastStreamActivityRef.current = Date.now();

    switch (event.type) {
      case 'message_start': {
        const messageId = event.message?.id || generatePrefixedId('assistant');
        currentModelRef.current = event.message?.model || null;
        messageStartTimeRef.current = Date.now();
        sawToolSinceTextRef.current = false;
        setIsStreaming(true);

        isThinkingRef.current = false;
        thinkingStartRef.current = null;
        thinkingDurationRef.current = 0;
        setIsThinking(false);
        setThinkingDuration(0);

        // Decide WHICH bubble this round writes into, and seed the buffers,
        // SYNCHRONOUSLY — never inside the setMessages updater. React defers
        // that updater to the next render (message_stop / setIsStreaming have
        // always queued an update first, so there is no eager path), and the
        // deltas that follow message_start in the same WebSocket burst land in
        // streamBufferRef BEFORE it runs. Seeding in the updater then
        // overwrote them: the first words of the round vanished. With a
        // ```todos block that meant the opening fence was lost, so the JSON
        // painted as a plain paragraph and its closing ``` opened a code block
        // that swallowed the prose after it; with plain prose a paragraph
        // started mid-sentence. It also left currentMessageIdRef on the
        // un-rendered new id until the render, so a message_stop in the same
        // burst missed the bubble and left it streaming.
        const plan = planMessageStart(messageId, sinceLastActivity);
        currentMessageIdRef.current = plan.id;
        streamBufferRef.current = plan.text;
        thinkingBufferRef.current = plan.thinking;
        lastBubbleRef.current = { id: plan.id, text: plan.text, thinking: plan.thinking };

        let adopted = false;
        setMessages((prev) => {
          const idx = prev.findIndex((m) => m.id === plan.id);
          if (plan.kind === 'existing' && idx >= 0) return prev;
          if (plan.kind === 'new' && idx >= 0) {
            // A bubble with this id was queued by a caller in the same tick and
            // isn't rendered yet (session_resume inserts the running turn's row,
            // then points the stream at it). Adopt it instead of appending a
            // copy, and put its text IN FRONT of whatever deltas have already
            // landed. `adopted` keeps a re-run of this updater (StrictMode,
            // rebase) from prepending twice.
            if (!adopted && currentMessageIdRef.current === plan.id) {
              adopted = true;
              const existing = prev[idx];
              streamBufferRef.current = (existing.content || '') + streamBufferRef.current;
              thinkingBufferRef.current = (existing.thinking?.[0]?.content || '') + thinkingBufferRef.current;
              lastBubbleRef.current = {
                id: plan.id,
                text: streamBufferRef.current,
                thinking: thinkingBufferRef.current,
              };
            }
            return prev;
          }
          if (plan.kind === 'continue' && idx >= 0) {
            const target = prev[idx];
            // Steer continuation: move the earlier assistant bubble to sit
            // right after the steer message it's now answering, instead of
            // leaving it stranded above — so the transcript reads
            // top-to-bottom as one uninterrupted reply: prompt, steer,
            // reply (all of it), rather than reply-fragment, steer, a
            // second disconnected reply.
            if (plan.steer && idx === prev.length - 2) {
              return [
                ...prev.slice(0, idx),
                prev[idx + 1],
                { ...target, isStreaming: true },
              ];
            }
            return [
              ...prev.slice(0, idx),
              { ...target, isStreaming: true },
              ...prev.slice(idx + 1),
            ];
          }

          return [
            ...prev,
            {
              id: plan.id,
              role: 'assistant',
              content: plan.text,
              timestamp: Date.now(),
              isStreaming: true,
              tools: [],
              thinking: [],
              metadata: {
                stats: {
                  model: currentModelRef.current || undefined,
                },
              },
            },
          ];
        });
        break;
      }

      case 'content_block_start': {
        if (event.content_block?.type === 'tool_use') {
          const toolId = event.content_block.id || null;
          const toolName = event.content_block.name || 'Unknown Tool';
          currentToolIdRef.current = toolId;
          currentToolNameRef.current = toolName;
          toolInputBufferRef.current = '';
          // A tool now sits between the previous text block and the next one,
          // so the next text block legitimately starts a new paragraph.
          sawToolSinceTextRef.current = true;

          if (toolId && currentMessageIdRef.current) {
            const messageId = currentMessageIdRef.current;
            setMessages((prev) => {
              const lastIdx = prev.findIndex(m => m.id === messageId);
              if (lastIdx < 0) return prev;

              const last = prev[lastIdx];
              if (last.tools?.some(t => t.id === toolId)) return prev;

              const pendingTool = pendingToolsRef.current.get(toolId);
              const pendingResult = pendingToolResultsRef.current.get(toolId);

              const streamingTool: ToolUse = {
                id: toolId,
                name: toolName,
                displayName: formatToolDisplayName(toolName, pendingTool?.input),
                input: pendingTool?.input || {},
                status: pendingResult ? (pendingResult.partial ? 'running' : pendingResult.isError ? 'error' : 'success') : (pendingTool?.status || 'running'),
                isStreaming: !pendingResult || pendingResult.partial === true,
                streamingInput: '',
                result: pendingResult?.result,
                resultImages: pendingResult?.images,
                isError: pendingResult?.isError,
              };

              if (pendingTool) pendingToolsRef.current.delete(toolId);
              if (pendingResult) pendingToolResultsRef.current.delete(toolId);

              return [
                ...prev.slice(0, lastIdx),
                { ...last, tools: [...(last.tools || []), streamingTool] },
                ...prev.slice(lastIdx + 1),
              ];
            });
          }
        } else if (event.content_block?.type === 'tool_result') {
          const toolUseId = event.content_block.tool_use_id;
          let resultContent = '';
          const content = event.content_block.content;
          if (typeof content === 'string') {
            resultContent = content;
          } else if (Array.isArray(content)) {
            resultContent = (content as Array<{ type: string; text?: string }>)
              .filter((block) => block.type === 'text')
              .map((block) => block.text || '')
              .join('\n');
          }
          // A screenshot's picture rides in the SAME content array as its text
          // summary; keep it so the result pane can render the image inline
          // instead of just the filename it links to.
          const resultImages = extractResultImages(content);
          const isError = event.content_block.is_error === true;

          if (toolUseId) {
            setMessages((prev) => {
              for (let i = prev.length - 1; i >= 0; i--) {
                const msg = prev[i];
                if (msg.role === 'assistant' && msg.tools) {
                  const toolIdx = msg.tools.findIndex(t => t.id === toolUseId);
                  if (toolIdx >= 0) {
                    const updatedTools = [...msg.tools];
                    updatedTools[toolIdx] = {
                      ...updatedTools[toolIdx],
                      result: resultContent,
                      ...(resultImages.length ? { resultImages } : {}),
                      isError,
                      status: isError ? 'error' : 'success',
                      isStreaming: false,
                    };
                    return [
                      ...prev.slice(0, i),
                      { ...msg, tools: updatedTools },
                      ...prev.slice(i + 1),
                    ];
                  }
                }
              }
              pendingToolResultsRef.current.set(toolUseId, { result: resultContent, isError, images: resultImages });
              return prev;
            });
          }
        } else if (event.content_block?.type === 'text') {
          // ALL of a turn's narration stays in ONE bubble — even when tools run
          // between sentences. The old #135 path split off a NEW assistant
          // message whenever a tool sat between two text blocks; with a long
          // sequence of tool calls that fragmented the reply into embarrassing
          // one-line-per-tool bubbles. Tools are unaffected: MessageList pulls
          // every tool in the turn into a single ToolActivityGroup card, so the
          // narration only needs to read as one continuous reply.
          //
          // When a tool ran since the last text block, insert a paragraph break
          // so sentences across the gap don't run together (e.g. "…delete tool."
          // + "Deleting…"); consecutive text with no tool between keeps appending
          // mid-word ("Re" + "opened" → "Reopened"). Either way we keep the SAME
          // message — never start a new one.
          if (sawToolSinceTextRef.current) {
            sawToolSinceTextRef.current = false;
            if (streamBufferRef.current && !streamBufferRef.current.endsWith('\n\n')) {
              streamBufferRef.current += '\n\n';
            }
          }
        }
        break;
      }

      case 'content_block_delta': {
        if (event.delta?.type === 'text_delta' && event.delta.text) {
          if (isThinkingRef.current && thinkingStartRef.current) {
            thinkingDurationRef.current += Date.now() - thinkingStartRef.current;
            thinkingStartRef.current = null;
            isThinkingRef.current = false;
            setIsThinking(false);
            setThinkingDuration(thinkingDurationRef.current);
          }
          streamBufferRef.current += event.delta.text;
          updateStreamingContent();
        } else if (event.delta?.type === 'thinking_delta' && event.delta.thinking) {
          if (!isThinkingRef.current) {
            isThinkingRef.current = true;
            thinkingStartRef.current = Date.now();
            setIsThinking(true);
          }
          thinkingBufferRef.current += event.delta.thinking;
          updateStreamingContent();
        } else if (event.delta?.type === 'input_json_delta' && event.delta.partial_json) {
          toolInputBufferRef.current += event.delta.partial_json;

          if (currentToolIdRef.current && currentMessageIdRef.current) {
            const messageId = currentMessageIdRef.current;
            const toolId = currentToolIdRef.current;
            const inputJson = toolInputBufferRef.current;

            // H1: tool-input flush uses its OWN RAF handle so it neither
            // cancels nor is cancelled by the text/thinking flush above.
            if (toolRafIdRef.current) cancelAnimationFrame(toolRafIdRef.current);
            toolRafIdRef.current = requestAnimationFrame(() => {
              setMessages((prev) => {
                const lastIdx = prev.findIndex(m => m.id === messageId);
                if (lastIdx < 0) return prev;

                const last = prev[lastIdx];
                if (!last.tools) return prev;

                const toolIdx = last.tools.findIndex(t => t.id === toolId);
                if (toolIdx === -1) return prev;

                const tool = last.tools[toolIdx];
                if (tool.streamingInput === inputJson) return prev;

                let parsedInput = tool.input;
                try {
                  parsedInput = JSON.parse(inputJson);
                } catch {
                  // Keep existing input if parse fails
                }

                const updatedTools = [...last.tools];
                updatedTools[toolIdx] = {
                  ...tool,
                  streamingInput: inputJson,
                  input: parsedInput,
                };

                return [
                  ...prev.slice(0, lastIdx),
                  { ...last, tools: updatedTools },
                  ...prev.slice(lastIdx + 1),
                ];
              });
            });
          }
        }
        break;
      }

      case 'content_block_stop': {
        // H1: flush both pending RAFs (text + tool-input) before finalizing.
        if (textRafIdRef.current) {
          cancelAnimationFrame(textRafIdRef.current);
          textRafIdRef.current = null;
        }
        if (toolRafIdRef.current) {
          cancelAnimationFrame(toolRafIdRef.current);
          toolRafIdRef.current = null;
        }

        const messageId = currentMessageIdRef.current;
        const toolId = currentToolIdRef.current;
        const textContent = streamBufferRef.current;
        const thinkingContent = thinkingBufferRef.current;
        const toolInput = toolInputBufferRef.current;

        if (messageId) {
          setMessages((prev) => {
            const lastIdx = prev.findIndex(m => m.id === messageId);
            if (lastIdx < 0) return prev;

            const last = prev[lastIdx];
            if (last.id !== messageId) return prev;

            const updates: Partial<Message> = {};

            if (textContent && textContent !== last.content) {
              updates.content = textContent;
            }

            if (thinkingContent && thinkingContent !== last.thinking?.[0]?.content) {
              updates.thinking = [{
                id: `thinking-${last.id}`,
                content: thinkingContent,
              }];
            }

            if (toolInput && toolId && last.tools) {
              const toolIdx = last.tools.findIndex(t => t.id === toolId);
              if (toolIdx >= 0) {
                const tool = last.tools[toolIdx];
                let finalInput = tool.input;
                try {
                  finalInput = JSON.parse(toolInput);
                } catch {
                  // Keep existing input if parse fails
                }

                const updatedTools = [...last.tools];
                updatedTools[toolIdx] = {
                  ...tool,
                  input: finalInput,
                  streamingInput: toolInput,
                  isStreaming: false,
                };
                updates.tools = updatedTools;
              }
            }

            if (Object.keys(updates).length === 0) return prev;

            return [
              ...prev.slice(0, lastIdx),
              { ...last, ...updates },
              ...prev.slice(lastIdx + 1),
            ];
          });
        }

        if (isThinkingRef.current && thinkingStartRef.current) {
          thinkingDurationRef.current += Date.now() - thinkingStartRef.current;
          thinkingStartRef.current = null;
          isThinkingRef.current = false;
          setIsThinking(false);
          setThinkingDuration(thinkingDurationRef.current);
        }

        currentToolIdRef.current = null;
        currentToolNameRef.current = null;
        toolInputBufferRef.current = '';
        // The TEXT buffer is deliberately NOT cleared here. It holds the
        // bubble's whole text for the bubble's lifetime (seeded on continuation,
        // reset at message_stop / a new bubble). Clearing it on every block stop
        // wiped the continuation seed at the thinking block that opens each
        // tool round, so the next text block REPLACED the bubble's text instead
        // of appending: paragraphs vanished live while the saved row kept them
        // (27 Aug 2026 streaming investigation, finding 5).
        thinkingBufferRef.current = '';
        break;
      }

      case 'message_stop': {
        const messageId = currentMessageIdRef.current;
        const textContent = streamBufferRef.current;
        const thinkingContent = thinkingBufferRef.current;
        setIsStreaming(false);

        if (isThinkingRef.current && thinkingStartRef.current) {
          thinkingDurationRef.current += Date.now() - thinkingStartRef.current;
        }
        isThinkingRef.current = false;
        thinkingStartRef.current = null;
        setIsThinking(false);
        setThinkingDuration(thinkingDurationRef.current);

        if (messageId) {
          lastBubbleRef.current = { id: messageId, text: textContent, thinking: thinkingContent };
        }

        setMessages((prev) => {
          const lastIdx = prev.findIndex(m => m.id === messageId);
          if (lastIdx < 0) return prev;

          const last = prev[lastIdx];
          if (last.id === messageId) {
            const updates: Partial<Message> = { isStreaming: false };

            if (textContent && textContent !== last.content) {
              updates.content = textContent;
            }

            if (thinkingContent && thinkingContent !== last.thinking?.[0]?.content) {
              updates.thinking = [{ id: `thinking-${last.id}`, content: thinkingContent }];
            }
            return [
              ...prev.slice(0, lastIdx),
              { ...last, ...updates },
              ...prev.slice(lastIdx + 1),
            ];
          }
          return prev;
        });

        currentMessageIdRef.current = null;
        streamBufferRef.current = '';
        thinkingBufferRef.current = '';
        break;
      }
    }
  }, [updateStreamingContent, planMessageStart]);

  const handleToolUse = React.useCallback((msg: ToolUseMessage) => {
    const tool: ToolUse = {
      id: msg.tool.id,
      name: msg.tool.name,
      // Prefer a meaningful backend displayName; otherwise derive a readable one
      // from the raw name + input (the raw-name fallback read like "mcp wp-mcp
      // list pages" before this — #777).
      displayName: (msg.tool.displayName && msg.tool.displayName !== msg.tool.name.replace(/_/g, ' '))
        ? msg.tool.displayName
        : formatToolDisplayName(msg.tool.name, msg.tool.input as Record<string, unknown> | undefined),
      input: msg.tool.input,
      status: msg.tool.status,
      isStreaming: false,
      streamingInput: undefined,
    };

    setMessages((prev) => {
      let targetIdx = -1;
      for (let i = prev.length - 1; i >= 0; i--) {
        if (prev[i].role === 'assistant' && prev[i].isStreaming) {
          targetIdx = i;
          break;
        }
      }

      if (targetIdx === -1) {
        for (let i = prev.length - 1; i >= 0; i--) {
          if (prev[i].role === 'assistant') {
            targetIdx = i;
            break;
          }
        }
      }

      if (targetIdx === -1) {
        pendingToolsRef.current.set(tool.id, tool);
        return prev;
      }

      const target = prev[targetIdx];
      const existingToolIdx = target.tools?.findIndex((t) => t.id === tool.id) ?? -1;
      const updatedTools = [...(target.tools || [])];

      if (existingToolIdx >= 0) {
        const existingTool = updatedTools[existingToolIdx];
        const mergedTool = { ...existingTool, ...tool };

        const newInputKeys = Object.keys(tool.input || {});
        const existingInputKeys = Object.keys(existingTool.input || {});
        if (newInputKeys.length === 0 && existingInputKeys.length > 0) {
          mergedTool.input = existingTool.input;
        }

        updatedTools[existingToolIdx] = mergedTool;
      } else {
        pendingToolsRef.current.set(tool.id, tool);
        return prev;
      }

      let updatedMetadata = target.metadata;
      if (tool.name === 'TodoWrite' && Array.isArray(tool.input?.todos)) {
        updatedMetadata = {
          ...target.metadata,
          todos: {
            todos: tool.input.todos as any[],
            updatedAt: Date.now(),
          },
        };
      }

      return [
        ...prev.slice(0, targetIdx),
        { ...target, tools: updatedTools, metadata: updatedMetadata },
        ...prev.slice(targetIdx + 1),
      ];
    });
  }, []);

  const handleToolResult = React.useCallback((msg: ToolResultMessage) => {
    // H7: the WS payload may use either camelCase (toolId/result/isError) or
    // snake_case (tool_use_id/content/is_error) depending on the backend path.
    // Normalize ONCE here at the WS boundary into properly typed locals instead
    // of scattering `as any` snake/camel fallbacks across the matching logic.
    // Runtime behavior is unchanged (same fields, same precedence).
    const raw = msg as ToolResultMessage & {
      tool_use_id?: string;
      content?: string;
      is_error?: boolean;
    };
    const toolIdToMatch: string | undefined = raw.toolId || raw.tool_use_id;
    const resultContent: string = raw.result || raw.content || '';
    const isError: boolean = Boolean(raw.isError || raw.is_error);
    // Screenshot tools answer with the picture itself. The backend forwards
    // those blocks as `images` next to the text summary — normalise them here,
    // at the same WS boundary that normalises everything else.
    const resultImages = extractResultImages(raw.images);

    setMessages((prev) => {
      if (!toolIdToMatch) {
        console.warn('Tool result received without tool ID:', msg);
        return prev;
      }

      let targetIdx = -1;
      for (let i = prev.length - 1; i >= 0; i--) {
        if (prev[i].role === 'assistant' && prev[i].tools) {
          const hasMatchingTool = prev[i].tools!.some(t => t.id === toolIdToMatch);
          if (hasMatchingTool) {
            targetIdx = i;
            break;
          }
        }
      }

      if (targetIdx === -1) {
        pendingToolResultsRef.current.set(toolIdToMatch, { result: resultContent, isError, images: resultImages, partial: msg.partial });
        return prev;
      }

      const target = prev[targetIdx];

      const updatedTools = target.tools!.map((tool) => {
        if (tool.id === toolIdToMatch) {
          if (msg.partial && (tool.status === 'success' || tool.status === 'error')) return tool;
          return {
            ...tool,
            result: resultContent,
            ...(resultImages.length ? { resultImages } : {}),
            isError: isError,
            status: msg.partial ? 'running' as const : isError ? 'error' as const : 'success' as const,
          };
        }
        return tool;
      });

      return [
        ...prev.slice(0, targetIdx),
        { ...target, tools: updatedTools },
        ...prev.slice(targetIdx + 1),
      ];
    });
  }, []);

  const handleResult = React.useCallback((msg: ResultMessage) => {
    setIsStreaming(false);

    // Ensure thinking state is fully cleared (safety net if message_stop was missed)
    if (isThinkingRef.current && thinkingStartRef.current) {
      thinkingDurationRef.current += Date.now() - thinkingStartRef.current;
    }
    isThinkingRef.current = false;
    thinkingStartRef.current = null;
    setIsThinking(false);
    setThinkingDuration(thinkingDurationRef.current);

    const clientDurationMs = messageStartTimeRef.current
      ? Date.now() - messageStartTimeRef.current
      : undefined;

    setMessages((prev) => {
      let targetIdx = -1;
      for (let i = prev.length - 1; i >= 0; i--) {
        if (prev[i].role === 'assistant') {
          targetIdx = i;
          break;
        }
      }

      if (targetIdx === -1) return prev;

      const target = prev[targetIdx];
      const existingStats = (target.metadata?.stats as MessageStats) || {};

      // After a reload mid-run this client never saw the turn start (no start time) and the
      // result may carry no duration, so measure from the turn's own user message instead:
      // the finished reply keeps its "Worked for …" line.
      const turnStart = prev.slice(0, targetIdx).reverse().find((m) => m.role === 'user')?.timestamp;
      const sinceUserMessage = typeof turnStart === 'number' ? Math.max(0, Date.now() - turnStart) || undefined : undefined;

      const updatedStats: MessageStats = {
        ...existingStats,
        durationMs: msg.duration_ms || clientDurationMs || sinceUserMessage,
        durationApiMs: msg.duration_api_ms,
        costUsd: msg.cost_usd,
        numTurns: msg.num_turns,
        // The run the backend filed this turn's plugin writes under (undo ledger).
        ...(msg.wpos_run_id ? { runId: msg.wpos_run_id } : {}),
      };

      // The turn is over. Clear isStreaming on EVERY message (not just the last
      // assistant bubble) and settle any tool still left in 'running'/'pending'
      // to 'success' — otherwise the merged working-status line keeps shimmering
      // and the per-tool spinner keeps spinning after the task is complete
      // (e.g. a final "Updating Widget Html" whose result event never arrived).
      //
      // EXCEPTION: interactive tools (AskUserQuestion / select_widget_revision)
      // are "running" because they're waiting for the USER, not for agent work.
      // Settling them on turn-end flipped the question straight to its
      // "Answer submitted" recap before the user ever answered (the auto-submit
      // bug). They MUST stay running until their real tool_result (the user's
      // answer) arrives.
      const INTERACTIVE_TOOLS = new Set(['AskUserQuestion', 'select_widget_revision']);
      // The Tasks panel reads its rows from the last TodoWrite tool's
      // `input.todos`. A step left `in_progress` — the final "verify with
      // browser screenshot" whose completion event never fires — keeps the
      // panel on "1 running" forever after the turn is over (kanban #735).
      // Settling those to `completed` mirrors how a still-"running" tool is
      // settled below, and matches the render-time rule
      // (settleTodosAtRunEnd) so the two halves can't disagree.
      //
      // ONLY `in_progress`. This briefly settled everything `!== 'completed'`,
      // which also swept up steps the agent never started — and this same code
      // runs when a turn ends on an abort, an error or credits running out. A
      // cut-off run would repaint its whole outstanding checklist green and
      // claim work that was never done, which is a worse failure than the
      // stuck spinner #735 was about: the panel goes from misreporting a
      // finished run to misreporting a failed one.
      //
      // The cost is that a `pending` step the agent never reached stays as a
      // dead "In Queue" row after a clean turn. That is cosmetic and, unlike
      // the alternative, true. Retiring it properly needs a fourth terminal
      // status ("never started") that the todos panel can render — that belongs
      // with the todos workstream, not here.
      //
      // Returns the same array reference when nothing changed so unrelated
      // tools aren't needlessly cloned.
      const finalizeTodos = (todos: unknown): unknown => {
        if (!Array.isArray(todos)) return todos;
        let changed = false;
        const next = todos.map((td) => {
          if (td && typeof td === 'object' && (td as TodoItem).status === 'in_progress') {
            changed = true;
            return { ...(td as TodoItem), status: 'completed' as const };
          }
          return td;
        });
        return changed ? next : todos;
      };
      const finalizeTools = (tools?: typeof target.tools) =>
        tools?.map((t) => {
          // Settle a stuck Tasks panel: flip any in-progress todo to completed.
          if (t.name === 'TodoWrite' && Array.isArray((t.input as any)?.todos)) {
            const settled = finalizeTodos((t.input as any).todos);
            if (settled !== (t.input as any).todos) {
              t = { ...t, input: { ...t.input, todos: settled } };
            }
          }
          return (t.status === 'running' || t.status === 'pending') && !INTERACTIVE_TOOLS.has(t.name)
            ? { ...t, status: 'success' as const }
            : t;
        });

      // The TodoWrite that drives the Tasks panel often sits on an EARLIER
      // (already-settled, non-streaming) assistant message whose tools are all
      // 'success' — so it wouldn't match the streaming/running guard below and
      // its stuck in-progress todo would never settle (#735). Find that last
      // TodoWrite-bearing message so we finalize it regardless of stream state.
      let lastTodoIdx = -1;
      for (let i = prev.length - 1; i >= 0; i--) {
        if (prev[i].tools?.some((t) => t.name === 'TodoWrite' && Array.isArray((t.input as any)?.todos))) {
          lastTodoIdx = i;
          break;
        }
      }

      return prev.map((m, i) => {
        if (i === targetIdx) {
          return {
            ...m,
            isStreaming: false,
            tools: finalizeTools(m.tools),
            metadata: { ...m.metadata, stats: updatedStats },
          };
        }
        if (i === lastTodoIdx || m.isStreaming || m.tools?.some((t) => t.status === 'running' || t.status === 'pending')) {
          return { ...m, isStreaming: false, tools: finalizeTools(m.tools) };
        }
        return m;
      });
    });

    currentMessageIdRef.current = null;
    currentModelRef.current = null;
    messageStartTimeRef.current = null;
    pendingToolsRef.current.clear();
    pendingToolResultsRef.current.clear();
  }, []);

  const pushSubagentLog = React.useCallback((parentToolUseId: string, log: SubagentLogEntry) => {
    setMessages(prev => {
      for (let i = prev.length - 1; i >= 0; i--) {
        const msg = prev[i];
        if (msg.tools) {
          const toolIdx = msg.tools.findIndex(t => t.id === parentToolUseId);
          if (toolIdx >= 0) {
            const tool = msg.tools[toolIdx];
            const updatedTools = [...msg.tools];
            updatedTools[toolIdx] = {
              ...tool,
              subagentLogs: [...(tool.subagentLogs || []), log],
            };
            return [
              ...prev.slice(0, i),
              { ...msg, tools: updatedTools },
              ...prev.slice(i + 1),
            ];
          }
        }
      }
      return prev;
    });
  }, []);

  const setError = React.useCallback((messageId: string, error: string) => {
    setIsStreaming(false);
    setMessages((prev) =>
      prev.map((msg) =>
        msg.id === messageId ? { ...msg, error, isStreaming: false } : msg
      )
    );
  }, []);

  const clearMessages = React.useCallback(() => {
    setMessages([]);
    setIsStreaming(false);
    setIsThinking(false);
    setThinkingDuration(0);
    streamBufferRef.current = '';
    thinkingBufferRef.current = '';
    currentMessageIdRef.current = null;
    lastBubbleRef.current = null;
    currentToolIdRef.current = null;
    isThinkingRef.current = false;
    thinkingStartRef.current = null;
    thinkingDurationRef.current = 0;
    pendingToolsRef.current.clear();
    pendingToolResultsRef.current.clear();
  }, []);

  const clearStreamingState = React.useCallback(() => {
    setIsStreaming(false);
    setIsThinking(false);
    setThinkingDuration(0);
    setMessages((prev) =>
      prev.map((msg) =>
        msg.isStreaming ? { ...msg, isStreaming: false } : msg
      )
    );
    streamBufferRef.current = '';
    thinkingBufferRef.current = '';
    currentMessageIdRef.current = null;
    lastBubbleRef.current = null;
    currentToolIdRef.current = null;
    isThinkingRef.current = false;
    thinkingStartRef.current = null;
    thinkingDurationRef.current = 0;
    pendingToolsRef.current.clear();
    pendingToolResultsRef.current.clear();
  }, []);

  // Timeout-based safety flush for stuck buffers
  React.useEffect(() => {
    if (!isStreaming) return;

    const flushTimeoutId = setTimeout(() => {
      const messageId = currentMessageIdRef.current;
      const textContent = streamBufferRef.current;
      const thinkingContent = thinkingBufferRef.current;

      if (messageId && (textContent || thinkingContent)) {
        setMessages((prev) => {
          const lastIdx = prev.findIndex(m => m.id === messageId);
          if (lastIdx < 0) return prev;

          const last = prev[lastIdx];
          if (last.id !== messageId) return prev;

          const updates: Partial<Message> = {};

          if (textContent && textContent !== last.content) {
            updates.content = textContent;
          }

          if (thinkingContent && thinkingContent !== last.thinking?.[0]?.content) {
            updates.thinking = [{
              id: `thinking-${last.id}`,
              content: thinkingContent,
            }];
          }

          if (Object.keys(updates).length === 0) return prev;

          return [
            ...prev.slice(0, lastIdx),
            { ...last, ...updates },
            ...prev.slice(lastIdx + 1),
          ];
        });
      }
    }, 500);

    return () => clearTimeout(flushTimeoutId);
  }, [isStreaming]);

  // Cleanup on unmount
  React.useEffect(() => {
    return () => {
      // H1: cancel both RAF handles on unmount.
      if (textRafIdRef.current) {
        cancelAnimationFrame(textRafIdRef.current);
      }
      if (toolRafIdRef.current) {
        cancelAnimationFrame(toolRafIdRef.current);
      }
    };
  }, []);

  return {
    messages,
    messagesRef,
    isStreaming,
    isThinking,
    thinkingDuration,
    addUserMessage,
    handleStreamEvent,
    handleToolUse,
    handleToolResult,
    handleResult,
    pushSubagentLog,
    setError,
    clearMessages,
    clearStreamingState,
    setMessages,
  };
}
