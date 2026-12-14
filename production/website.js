"use strict";

const form = document.querySelector("#website-form");
const sections = document.querySelector("#website-sections");
const statusText = document.querySelector("#website-status");
const add = document.querySelector("#add-section");
const draftButton = document.querySelector("#save-website");
const publish = document.querySelector("#publish-website");
const reset = document.querySelector("#reset-website");
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const fields = ["title", "headline", "credit", "imageAlt"];
let saved;
let busy = false;

function make(parent, tag, text, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text) node.textContent = text;
  parent.append(node);
  return node;
}

function sectionCount() {
  const cards = Array.from(sections.children);
  cards.forEach((card, index) => {
    card.querySelector("legend").textContent = `Section ${index + 1}`;
    card.querySelector("button").setAttribute("aria-label", `Remove section ${index + 1}`);
  });
  add.disabled = busy || cards.length >= 24;
}

function addSection(value, focus = false) {
  const card = make(sections, "fieldset", "", "website-fields");
  make(card, "legend");
  const heading = make(make(card, "label", "Heading"), "input");
  heading.className = "section-heading";
  heading.required = true;
  heading.maxLength = 300;
  heading.value = value.heading;
  const body = make(make(card, "label", "Text"), "textarea");
  body.className = "section-body";
  body.rows = 4;
  body.maxLength = 8000;
  body.value = value.body;
  const remove = make(card, "button", "Remove section", "secondary remove-section");
  remove.type = "button";
  remove.addEventListener("click", () => {
    card.remove();
    sectionCount();
    updateStatus();
    add.focus();
  });
  sectionCount();
  if (focus) heading.focus();
}

function current() {
  const page = Object.fromEntries(fields.map(name => [name, form.elements[name].value.trim()]));
  page.sections = Array.from(sections.children, card => ({
    heading: card.querySelector(".section-heading").value.trim(),
    body: card.querySelector(".section-body").value.trim(),
  }));
  return page;
}

function hasEdits() {
  return saved && JSON.stringify(saved.page) !== JSON.stringify(current());
}

function status(message, error = false) {
  statusText.textContent = message;
  statusText.classList.toggle("error", error);
}

function updateStatus(message) {
  const changed = hasEdits();
  draftButton.disabled = busy || !changed;
  publish.disabled = busy || !saved.canPublish || saved.externalChange || (!changed && saved.published);
  reset.hidden = !saved.externalChange;
  reset.disabled = busy;
  status(message || (saved.externalChange ? "The live homepage changed outside this editor." :
    changed ? "Unsaved homepage edits" : !saved.canPublish ? "Drafts are available. This server does not currently allow publishing." :
    saved.published ? "Homepage is up to date" : "Draft saved. Preview it before publishing."),
    saved.externalChange);
}

function render(data, message) {
  saved = data;
  for (const name of fields) form.elements[name].value = data.page[name];
  sections.replaceChildren();
  for (const section of data.page.sections) addSection(section);
  sectionCount();
  form.hidden = false;
  updateStatus(message);
}

function lockForm(locked) {
  busy = locked;
  for (const group of form.querySelectorAll("fieldset")) group.disabled = locked;
  sectionCount();
  updateStatus();
}

async function submit(mode) {
  if (busy || !saved || (mode !== "reset" && !form.reportValidity())) return;
  if (mode === "publish" && !window.confirm("Publish these edits to the public homepage?")) return;
  if (mode === "reset" && !window.confirm("Discard this draft and start again from the live homepage?")) return;
  const page = current();
  lockForm(true);
  status(mode === "publish" ? "Publishing…" : "Saving…");
  try {
    const response = await fetch("?action=website", {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify({ revision: saved.revision, mode, page }),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error);
    lockForm(false);
    render(data, mode === "publish" ? "Homepage published" : mode === "reset" ? "Draft restarted from the live homepage" : "Draft saved. Preview it before publishing.");
  } catch (error) {
    lockForm(false);
    status(error.message || "The homepage could not be saved.", true);
  }
}

form.addEventListener("input", () => updateStatus());
form.addEventListener("submit", event => { event.preventDefault(); submit("draft"); });
publish.addEventListener("click", () => submit("publish"));
reset.addEventListener("click", () => submit("reset"));
add.addEventListener("click", () => {
  addSection({ heading: "", body: "" }, true);
  status("New section added to your draft");
});
window.addEventListener("beforeunload", event => {
  if (hasEdits()) {
    event.preventDefault();
    event.returnValue = "";
  }
});

(async () => {
  try {
    const response = await fetch("?action=website", {cache: "no-store"});
    const data = await response.json();
    if (!response.ok) throw new Error(data.error);
    render(data);
  } catch (error) {
    status(error.message || "The homepage editor is temporarily unavailable.", true);
  }
})();
