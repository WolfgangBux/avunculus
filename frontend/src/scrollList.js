// Eintrag in einer scrollbaren Liste sichtbar machen – nur die Liste scrollen, nie das Fenster.
// (scrollIntoView scrollt alle Vorfahren mit: nach jedem automatischen Speichern sprang sonst das
// Formular neben der Liste hoch und runter.)

/**
 * box   die Liste mit overflow (ist sie nicht scrollbar, z. B. in der schmalen Ansicht, passiert nichts)
 * item  der Eintrag darin
 * block 'nearest' – nur scrollen, wenn er nicht ganz sichtbar ist; 'center' – in die Mitte
 */
export function scrollIntoList(box, item, block = 'nearest') {
  if (!box || !item || box.scrollHeight <= box.clientHeight) return
  const b = box.getBoundingClientRect()
  const r = item.getBoundingClientRect()
  if (block === 'center') box.scrollTop += (r.top + r.height / 2) - (b.top + b.height / 2)
  else if (r.top < b.top) box.scrollTop += r.top - b.top
  else if (r.bottom > b.bottom) box.scrollTop += r.bottom - b.bottom
}
