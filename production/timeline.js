"use strict";

const content = document.querySelector("#timeline-content");
const statusText = document.querySelector("#timeline-status");
const sectionNav = document.querySelector("#sections");
const save = document.querySelector("#save-order");
const discard = document.querySelector("#discard-order");
const csrf = document.querySelector('meta[name="csrf-token"]').content;
let saved;
let draftOrder;
let checking = false;
let saving = false;

function append(parent, tag, text, className) {
  const element = document.createElement(tag);
  if (className) element.className = className;
  if (text) element.textContent = text;
  parent.append(element);
  return element;
}

function chaptersAndSlots(rows) {
  const groups = new Map();
  const chapters = new Map();
  let chapter;
  for (const row of rows) {
    if (!groups.has(row.section)) groups.set(row.section, []);
    const group = groups.get(row.section);
    if (row.type === "chapter") {
      chapter = { heading: row, details: [] };
      chapters.set(row.id, chapter);
      group.push({ slot: true });
    } else if (chapter && chapter.heading.section === row.section && ["title", "detail"].includes(row.type)) {
      chapter.details.push(row);
    } else {
      group.push({ row });
      chapter = undefined;
    }
  }
  return { groups, chapters };
}

function numberedHeading(title, number) {
  const prefix = /^\s*chapter\s*\d+/i;
  if (prefix.test(title)) return title.replace(prefix, `Chapter ${number}`);
  return `Chapter ${number}${title.trim() ? `. ${title}` : ""}`;
}

function moveChapter(index, direction) {
  if (saving) return;
  const next = index + direction;
  const id = draftOrder[index];
  [draftOrder[index], draftOrder[next]] = [draftOrder[next], draftOrder[index]];
  render();
  const moved = document.getElementById(`chapter-${id}`);
  const buttons = moved.querySelectorAll("button");
  const sameDirection = buttons[direction < 0 ? 0 : 1];
  (sameDirection.disabled ? moved.querySelector("button:enabled") : sameDirection)?.focus();
}

function showRow(section, row) {
  const value = row.text;
  if (row.type === "section") append(section, "h2", value || `Section ${row.section}`, "timeline-period");
  else if (row.type === "segue" && value.trim()) append(section, "p", value, "timeline-segue");
  else if (["intro", "closing", "credits"].includes(row.type) && value.trim()) {
    append(section, "p", value, "timeline-bookend");
  } else if (["title", "detail"].includes(row.type) && value.trim()) {
    append(section, row.type === "title" ? "h4" : "p", value);
  }
}

function render(message) {
  const { groups, chapters } = chaptersAndSlots(saved.rows);
  const navigation = document.createDocumentFragment();
  const timeline = document.createDocumentFragment();
  append(navigation, "h2", "Sections");
  const moved = dirty();
  let index = 0;
  for (const [id, entries] of groups) {
    const section = append(timeline, "section", "", "timeline-section");
    section.id = `section-${id}`;
    const label = entries.find(entry => entry.row?.type === "section")?.row.text || `Section ${id}`;
    append(navigation, "a", label).href = `#${section.id}`;
    for (const entry of entries) {
      if (entry.row) {
        showRow(section, entry.row);
        continue;
      }
      const position = index++;
      const chapter = chapters.get(draftOrder[position]);
      const card = append(section, "article", "", "timeline-chapter");
      card.id = `chapter-${chapter.heading.id}`;
      const top = append(card, "div", "", "chapter-controls");
      append(top, "h3", moved ? numberedHeading(chapter.heading.text, position + 1) : chapter.heading.text || "Chapter");
      const controls = append(top, "div", "", "actions");
      for (const direction of [-1, 1]) {
        const word = direction === -1 ? "up" : "down";
        const button = append(controls, "button", direction === -1 ? "↑" : "↓", "secondary move-chapter");
        button.type = "button";
        button.setAttribute("aria-label", `Move chapter ${position + 1} ${word}`);
        button.title = `Move chapter ${word}`;
        button.disabled = saving || position + direction < 0 || position + direction >= draftOrder.length;
        button.addEventListener("click", () => moveChapter(position, direction));
      }
      for (const row of chapter.details) {
        if (row.text.trim()) append(card, row.type === "title" ? "h4" : "p", row.text);
      }
    }
  }
  content.replaceChildren(timeline);
  sectionNav.replaceChildren(navigation);
  save.disabled = saving || !moved;
  discard.disabled = saving || !moved;
  statusText.textContent = message || (moved ? "Unsaved chapter moves" : "Based on the latest saved schedule");
}

function dirty() {
  return !!saved && saved.rows.filter(row => row.type === "chapter").some((row, index) => row.id !== draftOrder[index]);
}

function load(schedule, message) {
  saved = schedule;
  draftOrder = schedule.rows.filter(row => row.type === "chapter").map(row => row.id);
  render(message);
}

async function refresh() {
  if (checking || saving || dirty() || document.hidden) return;
  checking = true;
  try {
    const response = await fetch("?action=schedule", { cache: "no-store" });
    if (response.status === 401) {
      content.replaceChildren();
      sectionNav.replaceChildren();
      statusText.textContent = "Your session expired. ";
      append(statusText, "a", "Enter your PIN again").href = "/production/?view=timeline";
      return;
    }
    if (!response.ok) throw new Error("Refresh failed.");
    const schedule = await response.json();
    if (saved?.revision !== schedule.revision && !dirty() && !saving) load(schedule);
  } catch (error) {
    if (!dirty()) statusText.textContent = saved ? "Showing the last loaded schedule. Refresh will retry." : "Timeline is temporarily unavailable.";
  } finally {
    checking = false;
  }
}

save.addEventListener("click", async () => {
  if (saving || !dirty()) return;
  saving = true;
  render("Saving chapter order…");
  try {
    const response = await fetch("?action=schedule", {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify({ revision: saved.revision, chapterOrder: draftOrder }),
    });
    const data = await response.json();
    if (response.status === 409) {
      throw new Error("The schedule changed since you opened it. Discard moves to load the latest version.");
    }
    if (!response.ok) throw new Error(data.error);
    saving = false;
    load(data, "Chapter order saved");
  } catch (error) {
    saving = false;
    render(error.message || "Chapter order could not be saved.");
  }
});

discard.addEventListener("click", () => {
  if (!saved || saving) return;
  load(saved, "Chapter moves discarded");
  refresh();
});

window.addEventListener("beforeunload", event => {
  if (dirty()) {
    event.preventDefault();
    event.returnValue = "";
  }
});
window.addEventListener("focus", refresh);
document.addEventListener("visibilitychange", refresh);
window.setInterval(refresh, 20000);
refresh();
