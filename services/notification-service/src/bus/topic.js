// AMQP topic matching: "*" = exactly one word, "#" = zero or more words.
export function topicMatches(pattern, routingKey) {
  const p = pattern.split('.');
  const w = routingKey.split('.');
  const match = (i, j) => {
    if (i === p.length) return j === w.length;
    if (p[i] === '#') {
      for (let k = j; k <= w.length; k++) if (match(i + 1, k)) return true;
      return false;
    }
    if (j === w.length) return false;
    return (p[i] === '*' || p[i] === w[j]) && match(i + 1, j + 1);
  };
  return match(0, 0);
}
