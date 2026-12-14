"use strict";

const statusText = document.querySelector("#status");
const save = document.querySelector("#save");
const download = document.querySelector("#download");
const content = document.querySelector("#schedule-content");
const navigation = document.querySelector("#sections");
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const endpoint = "?action=schedule";
const fields = new Map();
const labels = {
  document: "Film title", intro: "Introduction", section: "Section",
  segue: "Segue", chapter: "Chapter", title: "Title", detail: "Description",
  closing: "Closing", credits: "End credits",
};
let documentState;
let saving = false;
let refreshing;

function status(message, error = false) {
  statusText.textContent = message;
  statusText.classList.toggle("error", error);
}

function dirty() {
  return documentState?.rows.some(row => fields.get(row.id).value !== row.text) ?? false;
}

function resize(field) {
  field.style.height = "auto";
  field.style.height = `${field.scrollHeight + 2}px`;
}

function showSchedule(data) {
  fields.clear();
  content.replaceChildren();
  navigation.replaceChildren();
  const navHeading = document.createElement("h2");
  navHeading.textContent = "Sections";
  navigation.append(navHeading);
  for (const group of groupedRows(data.rows)) {
    const section = document.createElement("section");
    section.className = "schedule-section";
    section.id = `section-${group.section}`;
    const title = document.createElement("h2");
    const jump = document.createElement("a");
    jump.href = `#${section.id}`;
    const label = group.rows.find(row => row.type === "section");
    const updateTitles = value => {
      title.textContent = jump.textContent = value || `Section ${group.section}`;
    };
    updateTitles(label?.text);
    section.append(title);
    navigation.append(jump);

    for (const row of group.rows) {
      const line = document.createElement("div");
      line.className = `field ${row.type}`;
      const caption = document.createElement("label");
      caption.htmlFor = row.id;
      caption.textContent = labels[row.type];
      const field = document.createElement("textarea");
      field.id = row.id;
      field.rows = 1;
      field.maxLength = 6000;
      field.value = row.text;
      field.addEventListener("input", () => {
        resize(field);
        if (row === label) updateTitles(field.value);
        save.disabled = saving || !dirty();
        status(dirty() ? "Unsaved changes" : "All changes saved");
      });
      fields.set(row.id, field);
      line.append(caption, field);
      section.append(line);
    }
    content.append(section);
  }
  for (const field of fields.values()) resize(field);
  save.disabled = true;
  download.disabled = false;
  status("All changes saved");
}

function groupedRows(rows) {
  const groups = new Map();
  for (const row of rows) {
    if (!groups.has(row.section)) groups.set(row.section, []);
    groups.get(row.section).push(row);
  }
  return Array.from(groups, ([section, rows]) => ({ section, rows }));
}

function currentValues() {
  return Object.fromEntries(Array.from(fields, ([id, field]) => [id, field.value]));
}

function loadSchedule() {
  if (saving || dirty()) return;
  if (refreshing) return refreshing;
  refreshing = (async () => {
    try {
      const response = await fetch(endpoint, { cache: "no-store" });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error);
      if (documentState?.revision !== data.revision && !saving && !dirty()) {
        documentState = data;
        showSchedule(data);
      }
    } catch (error) {
      if (!dirty()) status(error.message || "The schedule could not be loaded.", true);
    } finally {
      refreshing = null;
    }
  })();
  return refreshing;
}

window.addEventListener("resize", () => {
  for (const field of fields.values()) resize(field);
});
window.addEventListener("focus", loadSchedule);
document.addEventListener("visibilitychange", () => {
  if (!document.hidden) loadSchedule();
});

save.addEventListener("click", async () => {
  if (saving || !dirty()) return;
  saving = true;
  save.disabled = true;
  status("Saving…");
  try {
    const response = await fetch(endpoint, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify({ revision: documentState.revision, values: currentValues() }),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error);
    documentState = data;
    status(dirty() ? "New changes are unsaved" : "All changes saved");
  } catch (error) {
    status(error.message || "Changes could not be saved.", true);
  } finally {
    saving = false;
    save.disabled = !dirty();
  }
});

window.addEventListener("beforeunload", event => {
  if (dirty()) {
    event.preventDefault();
    event.returnValue = "";
  }
});

function wrappedLineCount(text, font, size, maxWidth) {
  let count = 0;
  for (const paragraph of text.split("\n")) {
    let line = "";
    for (const word of paragraph.split(/\s+/)) {
      const candidate = line ? line + " " + word : word;
      if (font.widthOfTextAtSize(candidate, size) > maxWidth && line) {
        count++;
        line = word;
      } else {
        line = candidate;
      }
      while (line && font.widthOfTextAtSize(line, size) > maxWidth) {
        let length = Math.max(1, Math.floor(line.length * maxWidth / font.widthOfTextAtSize(line, size)));
        while (length > 1 && font.widthOfTextAtSize(line.slice(0, length), size) > maxWidth) length--;
        line = line.slice(length);
        count++;
      }
    }
    count++;
  }
  return count;
}

async function asset(name) {
  const response = await fetch(name);
  if (!response.ok) throw new Error("PDF font unavailable.");
  return response.arrayBuffer();
}

async function downloadPdf() {
  const { PDFDocument, rgb } = window.PDFLib;
  const pdf = await PDFDocument.create();
  pdf.registerFontkit(window.fontkit);
  const fontBytes = await Promise.all([asset("DejaVuSans.ttf"), asset("DejaVuSans-Bold.ttf")]);
  const [normal, bold] = await Promise.all(fontBytes.map(bytes => pdf.embedFont(bytes)));
  const form = pdf.getForm();
  const width = 595.28;
  const defaultHeight = 841.89;
  const margin = 46;
  const rowWidth = width - 2 * margin;
  const values = currentValues();
  const groups = groupedRows(documentState.rows.map(row => ({ ...row, text: values[row.id] })));
  const filmTitle = values[documentState.rows[0].id] || "The Art of Being";
  const colors = {
    chapter: rgb(.87, .95, .90), section: rgb(.87, .95, .90),
    segue: rgb(.89, .85, .96), intro: rgb(.93, .96, .94),
    closing: rgb(.93, .96, .94), credits: rgb(.93, .96, .94),
  };
  const ink = rgb(.14, .30, .25);
  pdf.setTitle(`${filmTitle} – Production schedule`);

  for (const [index, group] of groups.entries()) {
    let total = 0;
    for (const row of group.rows) {
      row.size = row.type === "document" ? 20 : row.type === "section" ? 15 : 10.5;
      row.font = row.type === "detail" ? normal : bold;
      const lines = wrappedLineCount(row.text, row.font, row.size, rowWidth - 28);
      row.height = Math.max(25, lines * row.size * 1.43 + 12);
      total += row.height + 3;
    }
    const height = Math.max(defaultHeight, Math.ceil(total + 115));
    const page = pdf.addPage([width, height]);
    page.drawText("PRODUCTION SCHEDULE", { x: margin, y: height - 42, size: 9, font: normal, color: ink });
    let top = height - 61;
    for (const row of group.rows) {
      const y = top - row.height;
      if (colors[row.type]) {
        page.drawRectangle({ x: margin, y, width: rowWidth, height: row.height, color: colors[row.type] });
      }
      const field = form.createTextField(row.id);
      field.enableMultiline();
      field.setText(row.text);
      field.addToPage(page, {
        x: margin + 7, y: y + 3, width: rowWidth - 14, height: row.height - 6,
        font: row.font, borderWidth: 0, backgroundColor: colors[row.type] || rgb(1, 1, 1),
      });
      field.setFontSize(row.size);
      field.updateAppearances(row.font);
      top = y - 3;
    }
    page.drawText(`${index + 1} / ${groups.length}`, { x: width - margin - 24, y: 24, size: 9, font: normal, color: ink });
  }
  const bytes = await pdf.save({updateFieldAppearances: false});
  const url = URL.createObjectURL(new Blob([bytes], {type: "application/pdf"}));
  const link = document.createElement("a");
  link.download = "The-Art-of-Being-Production-Schedule.pdf";
  link.href = url;
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

download.addEventListener("click", async () => {
  download.disabled = true;
  try {
    await loadSchedule();
    await downloadPdf();
  } catch (error) {
    status("The PDF could not be generated. Your schedule is still available here.", true);
  } finally {
    download.disabled = false;
  }
});

loadSchedule();
