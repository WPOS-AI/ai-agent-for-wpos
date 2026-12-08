import * as React from 'react';

interface AnimatedStreamingTextProps {
  text: string;
  isStreaming: boolean;
  speed?: number;
}

export function AnimatedStreamingText({
  text,
  isStreaming,
  speed = 20,
}: AnimatedStreamingTextProps) {
  const [displayed, setDisplayed] = React.useState(isStreaming ? '' : text);
  const targetRef = React.useRef(text);

  React.useEffect(() => {
    if (!isStreaming) {
      setDisplayed(text);
      return;
    }

    targetRef.current = text;
    let idx = displayed.length;

    const interval = setInterval(() => {
      const target = targetRef.current;
      if (idx >= target.length) {
        clearInterval(interval);
        return;
      }
      idx++;
      setDisplayed(target.slice(0, idx));
    }, speed);

    return () => clearInterval(interval);
  }, [text, isStreaming, speed]);

  return (
    <span>
      {displayed}
      {isStreaming && (
        <span className="inline-block w-[6px] h-[14px] bg-[var(--text-body)] ms-[2px] rounded-sm animate-pulse" />
      )}
    </span>
  );
}
