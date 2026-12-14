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
const library = document.querySelector("#image-library");
const libraryGrid = document.querySelector("#media-grid");
const libraryStatus = document.querySelector("#image-library-status");
const uploadForm = document.querySelector("#image-upload");
const uploadButton = uploadForm.querySelector("button");
const heroFields = document.querySelector("#hero-image-fields");
let media = [];
let mediaTarget = null;
let mediaBusy = false;
let saved;
let busy = false;

function make(parent, tag, text, className) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text) node.textContent = text;
  parent.append(node);
  return node;
}

function imageUrl(id) {
  return `?action=library-image&id=${encodeURIComponent(id)}`;
}

function libraryMessage(message, error = false) {
  libraryStatus.textContent = message;
  libraryStatus.classList.toggle("error", error);
}

function listImages(data) {
  media = data.images;
  libraryMessage(`JPEG, PNG, WebP or GIF · Up to ${Math.floor(data.maxBytes / 1024 / 1024 * 10) / 10} MB per image.`);
  libraryGrid.replaceChildren();
  if (!media.length) make(libraryGrid, "p", "No images uploaded yet.");
  for (const entry of media) {
    const card = make(libraryGrid, "article", "", "media-card");
    const image = make(card, "img");
    image.src = imageUrl(entry.id);
    image.alt = "";
    image.loading = "lazy";
    const title = make(card, "h3", entry.name);
    title.tabIndex = -1;
    if (data.uploaded === entry.id) title.focus();
    make(card, "p", `${entry.width} × ${entry.height} px`);
    const actions = make(card, "div", "", "media-card-actions");
    const link = make(actions, "a", "Download", "button-link");
    link.href = imageUrl(entry.id) + "&download=1";
    link.setAttribute("aria-label", `Download ${entry.name}`);
    if (mediaTarget) {
      const select = make(actions, "button", "Use image", "primary");
      select.type = "button";
      select.setAttribute("aria-label", `Use image ${entry.name}`);
      select.addEventListener("click", () => {
        mediaTarget(entry.id);
        library.close();
      });
    }
  }
}

async function loadLibrary(upload = false) {
  if (mediaBusy) return;
  mediaBusy = true;
  uploadButton.disabled = true;
  libraryMessage(upload ? "Uploading image…" : "Loading image library…");
  try {
    const options = upload
      ? {method: "POST", headers: {"X-CSRF-Token": csrf}, body: new FormData(uploadForm)}
      : {cache: "no-store"};
    const response = await fetch("?action=image-library", options);
    const data = await response.json();
    if (!response.ok) throw new Error(data.error);
    listImages(data);
    if (upload) uploadForm.reset();
  } catch (error) {
    libraryMessage(error.message || "The image library is temporarily unavailable.", true);
  } finally {
    mediaBusy = false;
    uploadButton.disabled = false;
  }
}

function openLibrary(target = null) {
  mediaTarget = target;
  libraryGrid.replaceChildren();
  library.showModal();
  loadLibrary();
}

function imageFields(parent, {id = null, width = null, alt = "", hero = false} = {}) {
  const container = make(parent, "div", "", "cms-image-controls");
  const preview = make(container, "img", "", "cms-image-thumbnail");
  preview.alt = "";
  const details = make(container, "div", "", "cms-image-details");
  const idField = make(details, "input", "", "image-id");
  idField.type = "hidden";
  idField.value = id || "";
  const choose = make(details, "button", hero || id ? "Choose image" : "Insert image", "secondary");
  choose.type = "button";
  choose.setAttribute("aria-label", hero ? "Choose homepage artwork" : "Insert section image");
  const properties = make(details, "div", "", "cms-image-properties");
  const altField = hero ? form.elements.imageAlt : make(make(properties, "label", "Image description"), "input", "", "image-alt");
  if (!hero) {
    altField.value = alt;
    altField.maxLength = 400;
  }
  const size = make(make(properties, "label", "Image width (px)"), "input", "", "image-width");
  size.type = "number";
  size.min = "60";
  size.max = "1600";
  size.step = "1";
  size.placeholder = "Auto";
  size.value = width ?? "";
  let remove;
  if (!hero) {
    remove = make(details, "button", "Remove image", "secondary");
    remove.type = "button";
  }
  function refresh() {
    const selected = idField.value;
    preview.hidden = !selected && !hero;
    if (!preview.hidden) preview.src = selected ? imageUrl(selected) : "film-artwork.webp";
    properties.hidden = !selected && !hero;
    size.disabled = properties.hidden;
    altField.disabled = properties.hidden;
    if (remove) remove.hidden = !selected;
  }
  choose.addEventListener("click", () => openLibrary(selected => {
    if (idField.value !== selected) altField.value = "";
    idField.value = selected;
    refresh();
    updateStatus();
  }));
  if (remove) remove.addEventListener("click", () => {
    idField.value = "";
    altField.value = "";
    size.value = "";
    refresh();
    updateStatus();
    choose.focus();
  });
  refresh();
}

function imageValues(container) {
  const size = container.querySelector(".image-width").value;
  return [container.querySelector(".image-id").value || null, size === "" ? null : Number(size)];
}

function sectionCount() {
  const cards = Array.from(sections.children);
  cards.forEach((card, index) => {
    card.querySelector("legend").textContent = `Section ${index + 1}`;
    card.querySelector(".remove-section").setAttribute("aria-label", `Remove section ${index + 1}`);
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
  imageFields(card, {id: value.image, width: value.imageWidth, alt: value.imageAlt});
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
  [page.heroImage, page.heroWidth] = imageValues(heroFields);
  page.sections = Array.from(sections.children, card => {
    const [image, imageWidth] = imageValues(card);
    return {
      heading: card.querySelector(".section-heading").value.trim(),
      body: card.querySelector(".section-body").value.trim(),
      image,
      imageAlt: card.querySelector(".image-alt").value.trim(),
      imageWidth,
    };
  });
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
  heroFields.replaceChildren();
  imageFields(heroFields, {id: data.page.heroImage, width: data.page.heroWidth, hero: true});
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

document.querySelector("#open-image-library").addEventListener("click", () => openLibrary());
document.querySelector("#close-image-library").addEventListener("click", () => { if (!mediaBusy) library.close(); });
uploadForm.addEventListener("submit", event => { event.preventDefault(); loadLibrary(true); });
library.addEventListener("cancel", event => { if (mediaBusy) event.preventDefault(); });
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
