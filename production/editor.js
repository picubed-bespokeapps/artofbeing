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
  window.addEventListener("resize", () => {
    for (const field of fields.values()) resize(field);
  });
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

async function loadSchedule() {
  try {
    const response = await fetch(endpoint);
    const data = await response.json();
    if (!response.ok) throw new Error(data.error);
    documentState = data;
    showSchedule(data);
  } catch (error) {
    status(error.message || "The schedule could not be loaded.", true);
  }
}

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

function downloadPdf() {
  const { jsPDF } = window.jspdf;
  const metric = new jsPDF({ unit: "pt", format: "a4" });
  const width = metric.internal.pageSize.getWidth();
  const defaultHeight = metric.internal.pageSize.getHeight();
  const values = currentValues();
  const groups = groupedRows(documentState.rows.map(row => ({ ...row, text: values[row.id] })));
  const filmTitle = values[documentState.rows[0].id] || "The Art of Being";
  const margin = 46;
  const rowWidth = width - 2 * margin;
  const colors = { section: "#ddf3e6", chapter: "#ddf3e6", segue: "#e1d8f2", intro: "#edf4ef", closing: "#edf4ef", credits: "#edf4ef" };

  for (const group of groups) {
    group.height = 77;
    for (const row of group.rows) {
      row.size = row.type === "document" ? 21 : row.type === "section" ? 16 : 11;
      row.bold = row.type !== "detail";
      metric.setFont("helvetica", row.bold ? "bold" : "normal");
      metric.setFontSize(row.size);
      const lines = metric.splitTextToSize(row.text || " ", rowWidth - 23);
      row.height = Math.max(27, lines.length * row.size * 1.3 + 15);
      group.height += row.height + 3;
    }
    group.height = Math.max(defaultHeight, Math.ceil(group.height + 48));
  }

  const pdf = new jsPDF({ unit: "pt", format: [width, groups[0].height] });
  pdf.setProperties({ title: `${filmTitle} – Production schedule` });
  groups.forEach((group, index) => {
    if (index) pdf.addPage([width, group.height], "portrait");
    pdf.setFont("helvetica", "normal");
    pdf.setFontSize(10);
    pdf.setTextColor("#33594b");
    pdf.text("PRODUCTION SCHEDULE", margin, 43);
    let y = 66;
    for (const row of group.rows) {
      if (colors[row.type]) {
        pdf.setFillColor(colors[row.type]);
        pdf.roundedRect(margin, y, rowWidth, row.height, 3, 3, "F");
      }
      const field = new pdf.AcroFormTextField();
      field.fieldName = row.id;
      field.Rect = [margin + 7, y + 3, rowWidth - 14, row.height - 6];
      field.multiline = true;
      field.fontName = "helvetica";
      field.fontStyle = row.bold ? "bold" : "normal";
      field.fontSize = row.size;
      field.value = row.text;
      field.defaultValue = row.text;
      pdf.addField(field);
      y += row.height + 3;
    }
    pdf.setFontSize(9);
    pdf.setTextColor("#33594b");
    pdf.text(`${index + 1} / ${groups.length}`, width - margin, group.height - 26, { align: "right" });
  });
  pdf.save("The-Art-of-Being-Production-Schedule.pdf");
}

download.addEventListener("click", () => {
  try {
    downloadPdf();
  } catch (error) {
    status("The PDF could not be generated. Your schedule is still available here.", true);
  }
});

loadSchedule();
