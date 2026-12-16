import { Fragment, type ReactNode } from 'react';

// Rendu minimal et sûr du Markdown de l'assistant : **gras**, listes « - » et retours à la ligne.
// Aucun HTML n'est interprété (pas de dangerouslySetInnerHTML) : le texte reste du texte.
function inline(text: string): ReactNode[] {
  return text.split(/(\*\*[^*]+\*\*)/g).map((part, i) =>
    part.startsWith('**') && part.endsWith('**') && part.length > 4
      ? <strong key={i} className="font-semibold">{part.slice(2, -2)}</strong>
      : <Fragment key={i}>{part}</Fragment>
  );
}

export default function SimpleMarkdown({ text }: { text: string }) {
  const blocks: ReactNode[] = [];
  let list: string[] = [];

  const flushList = () => {
    if (!list.length) return;
    blocks.push(
      <ul key={`ul-${blocks.length}`} className="list-disc ps-5 space-y-1">
        {list.map((item, i) => <li key={i}>{inline(item)}</li>)}
      </ul>
    );
    list = [];
  };

  text.split('\n').forEach((line) => {
    const item = line.match(/^\s*[-*•]\s+(.*)$/);
    if (item) {
      list.push(item[1]);
      return;
    }
    flushList();
    if (line.trim()) blocks.push(<p key={`p-${blocks.length}`}>{inline(line)}</p>);
  });
  flushList();

  return <div className="space-y-2 leading-relaxed">{blocks}</div>;
}
