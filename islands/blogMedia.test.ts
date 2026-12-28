import { describe, expect, it } from "vitest";
import { fitSize, insertBlock } from "./blogMedia";

describe("insertBlock", () => {
  it("puts the image between two paragraphs", () => {
    expect(insertBlock("Eins.\n\nZwei.", "![a](b)", 5).text).toBe("Eins.\n\n![a](b)\n\nZwei.");
  });

  it("splits a paragraph at the cursor", () => {
    expect(insertBlock("EinsZwei", "![a](b)", 4).text).toBe("Eins\n\n![a](b)\n\nZwei");
  });

  it("leaves the cursor behind the image", () => {
    const { text, cursor } = insertBlock("", "![a](b)", 0);
    expect(text.slice(0, cursor)).toBe("![a](b)\n\n");
  });
});

describe("fitSize", () => {
  it("scales the longest edge down and keeps the ratio", () => {
    expect(fitSize(4000, 3000)).toEqual({ width: 1920, height: 1440 });
    expect(fitSize(3000, 4000)).toEqual({ width: 1440, height: 1920 });
  });

  it("never scales up", () => {
    expect(fitSize(800, 600)).toEqual({ width: 800, height: 600 });
  });
});
