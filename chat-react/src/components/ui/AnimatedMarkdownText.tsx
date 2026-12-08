import * as React from 'react';

interface AnimatedMarkdownTextProps {
  content: string;
  isStreaming: boolean;
  speed?: number;
}

export function AnimatedMarkdownText({
  content,
  isStreaming,
  speed = 30,
}: AnimatedMarkdownTextProps) {
  const [visibleLength, setVisibleLength] = React.useState(
    isStreaming ? 0 : content.length
  );
  const prevContentRef = React.useRef(content);

  React.useEffect(() => {
    if (!isStreaming) {
      setVisibleLength(content.length);
      return;
    }

    // Only animate new content that was appended
    const prevLen = prevContentRef.current.length;
    prevContentRef.current = content;

    if (content.length <= prevLen) return;

    // Reveal new characters gradually
    let current = prevLen;
    const interval = setInterval(() => {
      current += 3; // reveal 3 chars at a time for speed
      if (current >= content.length) {
        current = content.length;
        clearInterval(interval);
      }
      setVisibleLength(current);
    }, speed);

    return () => clearInterval(interval);
  }, [content, isStreaming, speed]);

  const visibleContent = content.slice(0, visibleLength);

  return (
    <span>
      {visibleContent}
      {isStreaming && visibleLength < content.length && (
        <span className="inline-block w-[2px] h-[1em] bg-[var(--text-body)] ms-[1px] animate-pulse" />
      )}
    </span>
  );
}
