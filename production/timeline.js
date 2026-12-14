"use strict";

const content = document.querySelector("#timeline-content");
const statusText = document.querySelector("#timeline-status");
const sectionNav = document.querySelector("#sections");
let lastRevision;
let checking = false;

function append(parent, tag, text, className) {
  const element = document.createElement(tag);
  if (className) element.className = className;
  if (text) element.textContent = text;
  parent.append(element);
  return element;
}

function showTimeline(rows) {
  const groups = new Map();
  for (const row of rows) {
    if (!groups.has(row.section)) groups.set(row.section, []);
    groups.get(row.section).push(row);
  }
  const navigation = document.createDocumentFragment();
  const timeline = document.createDocumentFragment();
  append(navigation, "h2", "Sections");
  for (const [id, entries] of groups) {
    const section = append(timeline, "section", "", "timeline-section");
    section.id = `section-${id}`;
    const label = entries.find(row => row.type === "section")?.text || `Section ${id}`;
    append(navigation, "a", label).href = `#${section.id}`;
    const transition = entries.find(row => row.type === "segue")?.text;
    if (transition) append(section, "p", transition, "timeline-segue");
    append(section, "h2", label, "timeline-period");
    let chapter;
    for (const row of entries) {
      const value = row.text.trim();
      if (row.type === "chapter") {
        chapter = append(section, "article", "", "timeline-chapter");
        append(chapter, "h3", value || "Chapter");
      } else if (row.type === "title" && value) {
        append(chapter ?? section, "h4", value);
      } else if (row.type === "detail" && value) {
        append(chapter ?? section, "p", value);
      } else if (["intro", "closing", "credits"].includes(row.type) && value) {
        append(section, "p", value, "timeline-bookend");
      }
    }
  }
  content.replaceChildren(timeline);
  sectionNav.replaceChildren(navigation);
}

async function refresh() {
  if (checking || document.hidden) return;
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
    if (lastRevision !== schedule.revision) {
      showTimeline(schedule.rows);
      lastRevision = schedule.revision;
    }
    statusText.textContent = "Based on the latest saved schedule";
  } catch (error) {
    statusText.textContent = lastRevision === undefined ? "Timeline is temporarily unavailable." : "Showing the last loaded schedule. Refresh will retry.";
  } finally {
    checking = false;
  }
}

window.addEventListener("focus", refresh);
document.addEventListener("visibilitychange", refresh);
window.setInterval(refresh, 20000);
refresh();
